import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../wayfinder'
/**
* @see \App\Http\Controllers\AgentController::callback
* @see app/Http/Controllers/AgentController.php:141
* @route '/agent/callback'
*/
export const callback = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: callback.url(options),
    method: 'post',
})

callback.definition = {
    methods: ["post"],
    url: '/agent/callback',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AgentController::callback
* @see app/Http/Controllers/AgentController.php:141
* @route '/agent/callback'
*/
callback.url = (options?: RouteQueryOptions) => {
    return callback.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AgentController::callback
* @see app/Http/Controllers/AgentController.php:141
* @route '/agent/callback'
*/
callback.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: callback.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::callback
* @see app/Http/Controllers/AgentController.php:141
* @route '/agent/callback'
*/
const callbackForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: callback.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::callback
* @see app/Http/Controllers/AgentController.php:141
* @route '/agent/callback'
*/
callbackForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: callback.url(options),
    method: 'post',
})

callback.form = callbackForm

/**
* @see \App\Http\Controllers\AgentController::problem
* @see app/Http/Controllers/AgentController.php:169
* @route '/agent/problem'
*/
export const problem = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: problem.url(options),
    method: 'post',
})

problem.definition = {
    methods: ["post"],
    url: '/agent/problem',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AgentController::problem
* @see app/Http/Controllers/AgentController.php:169
* @route '/agent/problem'
*/
problem.url = (options?: RouteQueryOptions) => {
    return problem.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AgentController::problem
* @see app/Http/Controllers/AgentController.php:169
* @route '/agent/problem'
*/
problem.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: problem.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::problem
* @see app/Http/Controllers/AgentController.php:169
* @route '/agent/problem'
*/
const problemForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: problem.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::problem
* @see app/Http/Controllers/AgentController.php:169
* @route '/agent/problem'
*/
problemForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: problem.url(options),
    method: 'post',
})

problem.form = problemForm

/**
* @see \App\Http\Controllers\AgentController::show
* @see app/Http/Controllers/AgentController.php:47
* @route '/agent/chat'
*/
export const show = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/agent/chat',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\AgentController::show
* @see app/Http/Controllers/AgentController.php:47
* @route '/agent/chat'
*/
show.url = (options?: RouteQueryOptions) => {
    return show.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AgentController::show
* @see app/Http/Controllers/AgentController.php:47
* @route '/agent/chat'
*/
show.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\AgentController::show
* @see app/Http/Controllers/AgentController.php:47
* @route '/agent/chat'
*/
show.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\AgentController::show
* @see app/Http/Controllers/AgentController.php:47
* @route '/agent/chat'
*/
const showForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\AgentController::show
* @see app/Http/Controllers/AgentController.php:47
* @route '/agent/chat'
*/
showForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\AgentController::show
* @see app/Http/Controllers/AgentController.php:47
* @route '/agent/chat'
*/
showForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: show.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

show.form = showForm

/**
* @see \App\Http\Controllers\AgentController::send
* @see app/Http/Controllers/AgentController.php:60
* @route '/agent/messages'
*/
export const send = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: send.url(options),
    method: 'post',
})

send.definition = {
    methods: ["post"],
    url: '/agent/messages',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AgentController::send
* @see app/Http/Controllers/AgentController.php:60
* @route '/agent/messages'
*/
send.url = (options?: RouteQueryOptions) => {
    return send.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AgentController::send
* @see app/Http/Controllers/AgentController.php:60
* @route '/agent/messages'
*/
send.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: send.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::send
* @see app/Http/Controllers/AgentController.php:60
* @route '/agent/messages'
*/
const sendForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: send.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::send
* @see app/Http/Controllers/AgentController.php:60
* @route '/agent/messages'
*/
sendForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: send.url(options),
    method: 'post',
})

send.form = sendForm

/**
* @see \App\Http\Controllers\AgentController::newMethod
* @see app/Http/Controllers/AgentController.php:213
* @route '/agent/new'
*/
export const newMethod = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: newMethod.url(options),
    method: 'post',
})

newMethod.definition = {
    methods: ["post"],
    url: '/agent/new',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AgentController::newMethod
* @see app/Http/Controllers/AgentController.php:213
* @route '/agent/new'
*/
newMethod.url = (options?: RouteQueryOptions) => {
    return newMethod.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AgentController::newMethod
* @see app/Http/Controllers/AgentController.php:213
* @route '/agent/new'
*/
newMethod.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: newMethod.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::newMethod
* @see app/Http/Controllers/AgentController.php:213
* @route '/agent/new'
*/
const newMethodForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: newMethod.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::newMethod
* @see app/Http/Controllers/AgentController.php:213
* @route '/agent/new'
*/
newMethodForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: newMethod.url(options),
    method: 'post',
})

newMethod.form = newMethodForm

/**
* @see \App\Http\Controllers\AgentController::confirm
* @see app/Http/Controllers/AgentController.php:227
* @route '/agent/drafts/{draft}/confirm'
*/
export const confirm = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: confirm.url(args, options),
    method: 'post',
})

confirm.definition = {
    methods: ["post"],
    url: '/agent/drafts/{draft}/confirm',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AgentController::confirm
* @see app/Http/Controllers/AgentController.php:227
* @route '/agent/drafts/{draft}/confirm'
*/
confirm.url = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { draft: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { draft: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            draft: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        draft: typeof args.draft === 'object'
        ? args.draft.id
        : args.draft,
    }

    return confirm.definition.url
            .replace('{draft}', parsedArgs.draft.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\AgentController::confirm
* @see app/Http/Controllers/AgentController.php:227
* @route '/agent/drafts/{draft}/confirm'
*/
confirm.post = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: confirm.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::confirm
* @see app/Http/Controllers/AgentController.php:227
* @route '/agent/drafts/{draft}/confirm'
*/
const confirmForm = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: confirm.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::confirm
* @see app/Http/Controllers/AgentController.php:227
* @route '/agent/drafts/{draft}/confirm'
*/
confirmForm.post = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: confirm.url(args, options),
    method: 'post',
})

confirm.form = confirmForm

/**
* @see \App\Http\Controllers\AgentController::discard
* @see app/Http/Controllers/AgentController.php:274
* @route '/agent/drafts/{draft}/discard'
*/
export const discard = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: discard.url(args, options),
    method: 'post',
})

discard.definition = {
    methods: ["post"],
    url: '/agent/drafts/{draft}/discard',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AgentController::discard
* @see app/Http/Controllers/AgentController.php:274
* @route '/agent/drafts/{draft}/discard'
*/
discard.url = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { draft: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { draft: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            draft: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        draft: typeof args.draft === 'object'
        ? args.draft.id
        : args.draft,
    }

    return discard.definition.url
            .replace('{draft}', parsedArgs.draft.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\AgentController::discard
* @see app/Http/Controllers/AgentController.php:274
* @route '/agent/drafts/{draft}/discard'
*/
discard.post = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: discard.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::discard
* @see app/Http/Controllers/AgentController.php:274
* @route '/agent/drafts/{draft}/discard'
*/
const discardForm = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: discard.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::discard
* @see app/Http/Controllers/AgentController.php:274
* @route '/agent/drafts/{draft}/discard'
*/
discardForm.post = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: discard.url(args, options),
    method: 'post',
})

discard.form = discardForm

/**
* @see \App\Http\Controllers\AgentController::undo
* @see app/Http/Controllers/AgentController.php:287
* @route '/agent/drafts/{draft}/undo'
*/
export const undo = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undo.url(args, options),
    method: 'post',
})

undo.definition = {
    methods: ["post"],
    url: '/agent/drafts/{draft}/undo',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AgentController::undo
* @see app/Http/Controllers/AgentController.php:287
* @route '/agent/drafts/{draft}/undo'
*/
undo.url = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { draft: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { draft: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            draft: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        draft: typeof args.draft === 'object'
        ? args.draft.id
        : args.draft,
    }

    return undo.definition.url
            .replace('{draft}', parsedArgs.draft.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\AgentController::undo
* @see app/Http/Controllers/AgentController.php:287
* @route '/agent/drafts/{draft}/undo'
*/
undo.post = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undo.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::undo
* @see app/Http/Controllers/AgentController.php:287
* @route '/agent/drafts/{draft}/undo'
*/
const undoForm = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: undo.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AgentController::undo
* @see app/Http/Controllers/AgentController.php:287
* @route '/agent/drafts/{draft}/undo'
*/
undoForm.post = (args: { draft: string | { id: string } } | [draft: string | { id: string } ] | string | { id: string }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: undo.url(args, options),
    method: 'post',
})

undo.form = undoForm

/**
* @see \App\Http\Controllers\AgentController::image
* @see app/Http/Controllers/AgentController.php:319
* @route '/agent/images/{message}/{index}'
*/
export const image = (args: { message: number | { id: number }, index: string | number } | [message: number | { id: number }, index: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: image.url(args, options),
    method: 'get',
})

image.definition = {
    methods: ["get","head"],
    url: '/agent/images/{message}/{index}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\AgentController::image
* @see app/Http/Controllers/AgentController.php:319
* @route '/agent/images/{message}/{index}'
*/
image.url = (args: { message: number | { id: number }, index: string | number } | [message: number | { id: number }, index: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            message: args[0],
            index: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        message: typeof args.message === 'object'
        ? args.message.id
        : args.message,
        index: args.index,
    }

    return image.definition.url
            .replace('{message}', parsedArgs.message.toString())
            .replace('{index}', parsedArgs.index.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\AgentController::image
* @see app/Http/Controllers/AgentController.php:319
* @route '/agent/images/{message}/{index}'
*/
image.get = (args: { message: number | { id: number }, index: string | number } | [message: number | { id: number }, index: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: image.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\AgentController::image
* @see app/Http/Controllers/AgentController.php:319
* @route '/agent/images/{message}/{index}'
*/
image.head = (args: { message: number | { id: number }, index: string | number } | [message: number | { id: number }, index: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: image.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\AgentController::image
* @see app/Http/Controllers/AgentController.php:319
* @route '/agent/images/{message}/{index}'
*/
const imageForm = (args: { message: number | { id: number }, index: string | number } | [message: number | { id: number }, index: string | number ], options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: image.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\AgentController::image
* @see app/Http/Controllers/AgentController.php:319
* @route '/agent/images/{message}/{index}'
*/
imageForm.get = (args: { message: number | { id: number }, index: string | number } | [message: number | { id: number }, index: string | number ], options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: image.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\AgentController::image
* @see app/Http/Controllers/AgentController.php:319
* @route '/agent/images/{message}/{index}'
*/
imageForm.head = (args: { message: number | { id: number }, index: string | number } | [message: number | { id: number }, index: string | number ], options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: image.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

image.form = imageForm

const agent = {
    callback: Object.assign(callback, callback),
    problem: Object.assign(problem, problem),
    show: Object.assign(show, show),
    send: Object.assign(send, send),
    new: Object.assign(newMethod, newMethod),
    confirm: Object.assign(confirm, confirm),
    discard: Object.assign(discard, discard),
    undo: Object.assign(undo, undo),
    image: Object.assign(image, image),
}

export default agent