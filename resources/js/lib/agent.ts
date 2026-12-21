import { reactive } from 'vue';
import { toast } from 'vue-sonner';
import { t } from '@/lib/i18n';

/**
 * The assistant chat behind the AI button (AgentWidget). Kept outside the component so the
 * chat, an answer on its way and the open/minimized state live on while pages change.
 * The server (AgentController) does all the work; this only shows and sends.
 */
export type AgentLine = {
    account?: string;
    account_type?: string;
    cost_center?: string;
    animal?: string;
    debit?: number;
    credit?: number;
    memo?: string;
};

export type AgentDraft = {
    id: string;
    tool: string;
    status: 'pending' | 'saved' | 'discarded' | 'undone' | 'expired';
    title: string | null;
    preview: {
        type?: string;
        date?: string;
        description?: string;
        party?: string;
        amount?: number;
        lines?: AgentLine[];
        item?: {
            name: string;
            unit?: string;
            mode?: string;
            before?: { qty: number };
            after?: { qty: number };
        };
        cancels?: string;
        photos?: number[];
        label?: string;
        message?: string;
    };
    result: { number?: string; cancelled?: string } | null;
    link: string | null;
    can_undo: boolean;
};

export type AgentMessage = {
    id: number;
    role: 'user' | 'assistant' | 'note' | 'watch';
    text: string;
    choices: string[];
    images: string[];
    drafts: string[];
    reply_to: AgentReply | null;
    at: string | null;
};

/** The earlier message a new one answers (swipe to reply). */
export type AgentReply = { id: number; mine: boolean; text: string };

type State = {
    open: boolean;
    loaded: boolean;
    connected: boolean;
    waiting: boolean;
    sending: boolean;
    unread: boolean;
    messages: AgentMessage[];
    drafts: Record<string, AgentDraft>;
    busyDraft: string | null;
    /** The message picked with a swipe, shown over the box until sent or cancelled. */
    replyTo: AgentReply | null;
};

const OPEN_KEY = 'khamar-agent-open';

function remembered(): boolean {
    try {
        return localStorage.getItem(OPEN_KEY) === '1';
    } catch {
        return false;
    }
}

export const agent = reactive<State>({
    open: remembered(),
    loaded: false,
    connected: true,
    waiting: false,
    sending: false,
    unread: false,
    messages: [],
    drafts: {},
    busyDraft: null,
    replyTo: null,
});

let timer: number | undefined;

function xsrf(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** The first problem the server gave, said with its reason; the default when there is none. */
/*
 * The hosting's own browser check (Hostinger's CDN answers "Checking your browser before accessing" with a 403
 * page, not the app). A fetch cannot pass it; opening the page again lets the browser pass it. So on a tap that
 * met it, keep the typed words (the widget saves them) and open the page again, once a minute at most.
 */
const RELOADED_KEY = 'momo-host-check';

async function hostCheck(response: Response): Promise<boolean> {
    if (
        response.status !== 403 ||
        (response.headers.get('content-type') ?? '').includes('json')
    ) {
        return false;
    }

    const page = await response
        .clone()
        .text()
        .catch(() => '');

    if (!/Checking your browser|Just a moment/i.test(page)) {
        return false;
    }

    let last = 0;

    try {
        last = Number(sessionStorage.getItem(RELOADED_KEY) ?? 0);
        sessionStorage.setItem(RELOADED_KEY, String(Date.now()));
    } catch {
        // no storage: still try once
    }

    if (Date.now() - last < 60_000) {
        toast.error(
            t(
                'হোস্টিং-এর নিরাপত্তা চেক পাতাটি আটকাচ্ছে। একটু পরে পাতাটি নিজে রিফ্রেশ করে আবার পাঠান; লেখা বাক্সেই থাকবে।',
            ),
        );

        return true;
    }

    toast(t('হোস্টিং-এর নিরাপত্তা চেক: পাতাটি আবার খুলছি, তারপর আবার পাঠান।'));
    window.setTimeout(() => location.reload(), 1200);

    return true;
}

async function problem(response: Response): Promise<string> {
    try {
        const body = await response.json();

        if (body?.error?.why) {
            return `${body.error.why} ${body.error.fix ?? ''}`.trim();
        }

        const first = body?.errors ? Object.values(body.errors)[0] : null;

        if (Array.isArray(first) && first[0]) {
            return String(first[0]);
        }

        if (body?.message) {
            return String(body.message);
        }
    } catch {
        // not JSON
    }

    return response.status === 419
        ? t('পাতার মেয়াদ শেষ। পাতাটি একবার রিফ্রেশ করুন।')
        : t('কাজটি হয়নি (:status)। একটু পরে আবার চেষ্টা করুন।', {
              status: response.status,
          });
}

function apply(data: {
    connected: boolean;
    waiting: boolean;
    messages: AgentMessage[];
    drafts: Record<string, AgentDraft>;
}): void {
    const lastBefore = agent.messages.at(-1)?.id;
    const wasLoaded = agent.loaded;
    agent.connected = data.connected;
    agent.waiting = data.waiting;
    agent.messages = data.messages;
    agent.drafts = Array.isArray(data.drafts) ? {} : data.drafts;
    agent.loaded = true;

    const last = data.messages.at(-1);
    const fresh =
        wasLoaded && last && last.id !== lastBefore && last.role !== 'user';
    const away = !agent.open || document.visibilityState === 'hidden';

    if (fresh && away) {
        agent.unread = true;
        // On top of the page, as the owner asked (10 Dec): the answer came, tap to read it.
        toast(
            last.role === 'watch'
                ? t('মোমো: আজ খেয়াল রাখুন')
                : t('মোমো উত্তর দিয়েছে'),
            {
                description: last.text.split('\n')[0].slice(0, 120),
                duration: 8000,
                action: { label: t('দেখুন'), onClick: () => setOpen(true) },
            },
        );
    }

    schedule();
}

async function call(
    method: 'GET' | 'POST',
    url: string,
    body?: FormData,
): Promise<boolean> {
    let response: Response;

    try {
        response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(method === 'POST' ? { 'X-XSRF-TOKEN': xsrf() } : {}),
            },
            ...(method === 'POST' ? { body } : {}),
        });
    } catch {
        if (method === 'POST') {
            toast.error(t('নেট নেই। নেট এলে আবার পাঠান, লেখা বাক্সেই থাকল।'));
        }

        return false;
    }

    if (!response.ok) {
        if (method === 'POST' && (await hostCheck(response))) {
            return false;
        }

        if (method === 'POST') {
            toast.error(await problem(response));
        }

        return false;
    }

    apply(await response.json());

    return true;
}

/** Polls quickly while an answer is on its way, slowly while the chat is open, else not. */
function schedule(): void {
    window.clearTimeout(timer);

    if (agent.waiting) {
        timer = window.setTimeout(refresh, 2500);
    } else if (agent.open) {
        timer = window.setTimeout(refresh, 60000);
    }
}

export async function refresh(): Promise<void> {
    if (document.visibilityState === 'hidden' && !agent.waiting) {
        schedule();

        return;
    }

    // "open": the person is looking at the chat, so the server sends no phone notification for its answer.
    const looking = agent.open && document.visibilityState === 'visible';
    await call('GET', looking ? '/agent/chat?open=1' : '/agent/chat');
}

export function setOpen(open: boolean): void {
    agent.open = open;

    if (open) {
        agent.unread = false;

        if (!agent.loaded) {
            void refresh();
        }
    }

    try {
        localStorage.setItem(OPEN_KEY, open ? '1' : '0');
    } catch {
        // private window: the chat just starts closed next time
    }

    schedule();
}

/** Sends the text and photos with the page the person is on. True when the server took it. */
export async function send(text: string, photos: File[]): Promise<boolean> {
    if (agent.sending || agent.waiting) {
        return false;
    }

    const form = new FormData();
    form.append('text', text);
    form.append('page', `${location.pathname}${location.search}`.slice(0, 255));
    photos.forEach((photo) => form.append('images[]', photo));

    if (agent.replyTo) {
        form.append('reply_to', String(agent.replyTo.id));
    }

    agent.sending = true;

    try {
        const taken = await call('POST', '/agent/messages', form);

        if (taken) {
            agent.replyTo = null;
        }

        return taken;
    } finally {
        agent.sending = false;
    }
}

export async function startNew(): Promise<void> {
    await call('POST', '/agent/new');
}

export async function draftAction(
    draft: AgentDraft,
    action: 'confirm' | 'discard' | 'undo',
): Promise<void> {
    agent.busyDraft = draft.id;

    try {
        const done = await call('POST', `/agent/drafts/${draft.id}/${action}`);

        if (done && action === 'confirm') {
            toast.success(t('খাতায় রাখা হয়েছে।'));
        }
    } finally {
        agent.busyDraft = null;
    }
}

/** A phone photo made small enough to send quickly (long side 1600px, JPEG). */
export async function shrink(file: File): Promise<File> {
    if (!file.type.startsWith('image/') || file.size < 600_000) {
        return file;
    }

    try {
        const bitmap = await createImageBitmap(file);
        const scale = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas
            .getContext('2d')
            ?.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise<Blob | null>((resolve) =>
            canvas.toBlob(resolve, 'image/jpeg', 0.85),
        );

        return blob
            ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', {
                  type: 'image/jpeg',
              })
            : file;
    } catch {
        return file;
    }
}

if (typeof window !== 'undefined') {
    document.addEventListener('visibilitychange', () => {
        if (
            document.visibilityState === 'visible' &&
            (agent.open || agent.waiting)
        ) {
            void refresh();
        }
    });
}
