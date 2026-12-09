<?php

namespace App\Agent;

use App\Mcp\Tools\KlokToolError;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Inertia\Support\SessionKey;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * One of the app's own forms, sent by the assistant as the person: the same route, its own `can:` checks, validation and
 * controller, so the assistant can do every form the app has (config/agent_actions.php) and nothing a form would not.
 * The caller decides whether it stays (a confirmed slip, or Klok's own token) or is rolled back (a draft's check).
 */
class FormAction
{
    /** @return array<string, array<string, mixed>> */
    public static function catalog(): array
    {
        /** @var array<string, array<string, mixed>> $catalog */
        $catalog = config('agent_actions', []);

        return $catalog;
    }

    /** Whether the person's role has the ability the action's route needs. */
    public static function allowed(User $user, string $action): bool
    {
        $spec = self::catalog()[$action] ?? null;
        $route = $spec ? Route::getRoutes()->getByName((string) $spec['route']) : null;

        if ($route === null) {
            return false;
        }

        foreach (self::abilities($route) as $ability) {
            if (! $user->hasAbility($ability)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Sends the form as the user. ['message' => the page's own toast, 'entries' => vouchers it booked].
     *
     * @param  array<string, mixed>  $params  route parameters (ids in the address)
     * @param  array<string, mixed>  $fields  the form's fields
     * @return array{message: string|null, entries: list<JournalEntry>, status: int}
     *
     * @throws KlokToolError
     * @throws ValidationException
     */
    public function run(User $user, string $action, array $params, array $fields): array
    {
        $spec = self::catalog()[$action] ?? null;

        if ($spec === null) {
            throw new KlokToolError("No action \"{$action}\". See list_app_actions.");
        }

        $route = Route::getRoutes()->getByName((string) $spec['route']);

        if ($route === null) {
            throw new KlokToolError("The app no longer has the form for \"{$action}\".");
        }

        foreach (self::abilities($route) as $ability) {
            if (! $user->hasAbility($ability)) {
                throw new KlokToolError(__('আপনার রোলে এই কাজের অনুমতি নেই। যার অনুমতি আছে (অ্যাডমিন) তাকে বলুন।')." ({$ability})");
            }
        }

        try {
            $url = route((string) $spec['route'], $params, false);
        } catch (Throwable) {
            throw new KlokToolError("\"{$action}\" needs these in params: ".implode(', ', array_keys((array) ($spec['params'] ?? []))));
        }

        $request = Request::create($url, (string) $spec['method'], $fields, [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));

        $matched = Route::getRoutes()->match($request);
        $request->setRouteResolver(fn () => $matched);

        $previousRequest = app('request');
        $previousUser = Auth::user();
        $before = (int) JournalEntry::query()->max('id');
        session()->forget([SessionKey::FLASH_DATA, 'errors']);

        app()->instance('request', $request);
        Auth::setUser($user);

        try {
            app('router')->substituteBindings($matched);
            app('router')->substituteImplicitBindings($matched);
            $response = $matched->run();
        } catch (ModelNotFoundException) {
            throw new KlokToolError('That record was not found. Look its id up again.');
        } catch (AuthorizationException) {
            throw new KlokToolError(__('আপনার রোলে এই কাজের অনুমতি নেই। যার অনুমতি আছে (অ্যাডমিন) তাকে বলুন।'));
        } catch (HttpExceptionInterface $e) {
            throw new KlokToolError($e->getMessage() !== '' ? $e->getMessage() : "The form refused it ({$e->getStatusCode()}).");
        } finally {
            app()->instance('request', $previousRequest);

            if ($previousUser !== null) {
                Auth::setUser($previousUser);
            }
        }

        $status = $response instanceof Response ? $response->getStatusCode() : 200;

        if ($status >= 400) {
            throw new KlokToolError("The form refused it ({$status}).");
        }

        // A form that refuses with back()->withErrors() answers with a redirect, not an exception.
        $errors = session()->pull('errors');

        if ($errors instanceof ViewErrorBag && $errors->any()) {
            throw ValidationException::withMessages($errors->getBag('default')->toArray());
        }

        /** @var array<string, mixed> $flash */
        $flash = (array) session()->pull(SessionKey::FLASH_DATA, []);
        $toast = $flash['toast'] ?? null;

        return [
            'message' => is_array($toast) ? (string) ($toast['message'] ?? '') : null,
            'entries' => array_values(JournalEntry::query()->where('id', '>', $before)->orderBy('id')->get()->all()),
            'status' => $status,
        ];
    }

    /** @return list<string> */
    private static function abilities(\Illuminate\Routing\Route $route): array
    {
        $abilities = [];

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:')) {
                $abilities[] = explode(',', substr($middleware, 4))[0];
            }
        }

        return $abilities;
    }
}
