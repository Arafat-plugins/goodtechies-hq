/**
 * Polish 047: Discord-style formatting in messages.
 *
 * What somebody types stays plain text in the database. This turns it into a small tree that
 * MessageBody draws with Vue elements — never HTML, so a message still cannot inject markup.
 *
 * Blocks (at the start of a line):
 *   # Heading   ## Smaller   ### Smallest
 *   > quoted line            (consecutive quoted lines are one quote)
 *   ```                      (a code block; an optional language word after the fence is dropped)
 *   code
 *   ```
 *
 * Inline:
 *   **bold**  *italic* or _italic_  __underline__  ~~strike~~  ||spoiler||  `code`
 *   \* — a backslash before a marker keeps the marker as plain text.
 *
 * Marks work around words, never inside one: a password such as `aB*cD9*x` or `aB\#9` is shown
 * as it was typed (the client, 31 Dec 2026: a password arrived without its two stars).
 * app/Support/MessageText.php follows the same rules for the previews.
 *
 * Inside code nothing is parsed: not formatting, not links, not mentions.
 *
 * Self-contained (no `@/` imports) so Node's own test runner can load it.
 */

export type InlineStyle = 'bold' | 'italic' | 'underline' | 'strike' | 'spoiler';

export type InlineNode =
    | { kind: 'text'; value: string }
    | { kind: 'code'; value: string }
    | { kind: InlineStyle; children: InlineNode[] };

export type Block =
    | { kind: 'paragraph'; inline: InlineNode[] }
    | { kind: 'heading'; level: 1 | 2 | 3; inline: InlineNode[] }
    | { kind: 'quote'; blocks: Block[] }
    | { kind: 'code'; value: string };

/** Longest first, so `**` is tried before `*` and `__` before `_`. */
const DELIMITERS: { mark: string; style: InlineStyle }[] = [
    { mark: '||', style: 'spoiler' },
    { mark: '**', style: 'bold' },
    { mark: '__', style: 'underline' },
    { mark: '~~', style: 'strike' },
    { mark: '*', style: 'italic' },
    { mark: '_', style: 'italic' },
];

const ESCAPABLE = new Set(['\\', '*', '_', '~', '|', '`', '#', '>']);

const MARKS = '*_~|';

/** What may stand right before a style, its own marks aside: a space, an opening bracket or quote. */
const BEFORE = /[\s([{"'“‘«/:,;–—-]/u;

/**
 * What may follow one. A Bengali ending may ("**Dhaka**তে"), and so may "'s". The single marks are
 * what passwords are full of, so only closing punctuation may stand between theirs and the next
 * space; a double mark looks at the next character alone ("**Price**:500"), but `__init__.py` is a name.
 */
const AFTER_SINGLE =
    /^(?:['’]\p{Script=Latin}+|[*_~|`.,!?;:…।()[\]{}"'“”‘’«»/–—-]|\p{Script=Bengali}|\p{Extended_Pictographic}|\uFE0F)*(?:\s|$)/u;
const AFTER_DOUBLE =
    /^[*_~|]*(?:\s|$|\.(?![\p{L}\p{N}])|[`,!?;:…।()[\]{}"'“”‘’«»/–—-]|\p{Script=Bengali}|\p{Extended_Pictographic})/u;

/** Where a backslash hides a mark: at the start of a word, not inside a password. */
const BEFORE_ESCAPE = /[\s([{"'“‘«*_~|]/u;

function mayOpen(text: string, at: number): boolean {
    let last = at - 1;

    while (last >= 0 && at - last < 12 && MARKS.includes(text[last])) {
        last -= 1;
    }

    return last < 0 || BEFORE.test(text[last]);
}

function mayClose(text: string, after: number, mark: string): boolean {
    // Far enough for any ending; a word longer than this is not one.
    return (mark.length === 1 && mark !== '`' ? AFTER_SINGLE : AFTER_DOUBLE).test(text.slice(after, after + 80));
}

function pushText(out: InlineNode[], value: string): void {
    if (value === '') {
        return;
    }

    const last = out[out.length - 1];

    if (last && last.kind === 'text') {
        last.value += value;
    } else {
        out.push({ kind: 'text', value });
    }
}

/**
 * Where the closing `mark` for an opener at `open` is, or -1. The content may not be empty or
 * begin/end with a space (so "2 * 3 * 4" stays arithmetic), a single `*` never closes on half
 * of a `**`, and a mark never closes inside a word (so snake_case_names and passwords stay).
 */
function findClose(text: string, open: number, mark: string, found: Map<string, number>): number {
    const start = open + mark.length;

    if (start >= text.length || /\s/u.test(text[start])) {
        return -1;
    }

    // Whether a mark can close does not depend on the opener, so the nearest close found for an
    // earlier opener still stands until it is passed. Without this a long message is slow to draw.
    const known = found.get(mark);

    if (known !== undefined && (known === -1 || known > start)) {
        return known;
    }

    let at = text.indexOf(mark, start + 1);

    while (at !== -1 && !closesAt(text, at, mark)) {
        at = text.indexOf(mark, at + 1);
    }

    found.set(mark, at);

    return at;
}

function closesAt(text: string, at: number, mark: string): boolean {
    if (text[at - 1] === '\\' || /\s/u.test(text[at - 1])) {
        return false;
    }

    if (mark === '*' && (text[at + 1] === '*' || text[at - 1] === '*')) {
        return false;
    }

    return mayClose(text, at + mark.length, mark);
}

export function parseInline(text: string): InlineNode[] {
    const out: InlineNode[] = [];
    let plainFrom = 0;
    let i = 0;
    let escaping = false;
    const found = new Map<string, number>();

    const flush = (to: number) => pushText(out, text.slice(plainFrom, to));

    while (i < text.length) {
        const char = text[i];

        if (char === '\\' && ESCAPABLE.has(text[i + 1] ?? '') && (escaping || i === 0 || BEFORE_ESCAPE.test(text[i - 1]))) {
            escaping = true;
            flush(i);
            pushText(out, text[i + 1]);
            i += 2;
            plainFrom = i;

            continue;
        }

        if (char === '`' && mayOpen(text, i)) {
            const close = text.indexOf('`', i + 1);

            if (close > i + 1 && mayClose(text, close + 1, '`')) {
                flush(i);
                out.push({ kind: 'code', value: text.slice(i + 1, close) });
                i = close + 1;
                plainFrom = i;

                continue;
            }
        }

        let matched = false;

        for (const { mark, style } of DELIMITERS) {
            if (!text.startsWith(mark, i)) {
                continue;
            }

            if (!mayOpen(text, i)) {
                break;
            }

            const close = findClose(text, i, mark, found);

            if (close === -1) {
                continue;
            }

            flush(i);
            out.push({ kind: style, children: parseInline(text.slice(i + mark.length, close)) });
            i = close + mark.length;
            plainFrom = i;
            matched = true;

            break;
        }

        if (!matched) {
            i += 1;
        }
    }

    flush(text.length);

    return out;
}

const HEADING = /^(#{1,3}) (.*\S.*)$/u;
/** The space is needed: a line may start with a `>` that is part of a password. */
const QUOTE = /^>(?: (.*))?$/u;
const FENCE = /^```/u;

export function parseMessage(body: string): Block[] {
    return parseLines(body.replace(/\r\n?/gu, '\n').split('\n'), true);
}

function parseLines(lines: string[], allowQuotes: boolean): Block[] {
    const blocks: Block[] = [];
    let paragraph: string[] = [];

    const endParagraph = () => {
        // Blank lines next to a heading, quote or code block are the gap between blocks, which
        // the screen draws itself.
        while (paragraph.length > 0 && paragraph[0].trim() === '') {
            paragraph.shift();
        }

        while (paragraph.length > 0 && paragraph[paragraph.length - 1].trim() === '') {
            paragraph.pop();
        }

        if (paragraph.length > 0) {
            blocks.push({ kind: 'paragraph', inline: parseInline(paragraph.join('\n')) });
        }

        paragraph = [];
    };

    for (let i = 0; i < lines.length; i++) {
        const line = lines[i];

        if (FENCE.test(line)) {
            const close = lines.findIndex((candidate, index) => index > i && /^```\s*$/u.test(candidate));
            const rest = line.slice(3);

            // ```code``` on one line is a block too.
            if (rest.length > 3 && rest.endsWith('```')) {
                endParagraph();
                blocks.push({ kind: 'code', value: rest.slice(0, -3) });

                continue;
            }

            if (close !== -1) {
                endParagraph();
                const first = /^[\w+#.-]*\s*$/u.test(rest) ? [] : [rest];
                blocks.push({ kind: 'code', value: [...first, ...lines.slice(i + 1, close)].join('\n') });
                i = close;

                continue;
            }
        }

        const heading = HEADING.exec(line);

        if (heading) {
            endParagraph();
            blocks.push({
                kind: 'heading',
                level: heading[1].length as 1 | 2 | 3,
                inline: parseInline(heading[2]),
            });

            continue;
        }

        if (allowQuotes && QUOTE.test(line)) {
            endParagraph();
            const quoted: string[] = [];

            while (i < lines.length && QUOTE.test(lines[i])) {
                quoted.push(QUOTE.exec(lines[i])?.[1] ?? '');
                i++;
            }

            i--;
            blocks.push({ kind: 'quote', blocks: parseLines(quoted, false) });

            continue;
        }

        paragraph.push(line);
    }

    endParagraph();

    return blocks;
}

/** True when the body uses any formatting at all — a plain message keeps its plain rendering. */
export function hasFormatting(body: string): boolean {
    const blocks = parseMessage(body);

    return !(blocks.length <= 1 && blocks.every((b) => b.kind === 'paragraph' && b.inline.every((n) => n.kind === 'text')));
}

/** True when the body has a heading, a quote or a code block — it cannot sit on one line with the time. */
export function hasBlocks(body: string): boolean {
    return parseMessage(body).some((b) => b.kind !== 'paragraph');
}

/**
 * The words without the marks — for previews (chat list, reply quote, banner, popups). A spoiler
 * stays hidden in a preview.
 */
export function plainText(body: string): string {
    const inline = (nodes: InlineNode[]): string =>
        nodes
            .map((node) =>
                node.kind === 'text' || node.kind === 'code'
                    ? node.value
                    : node.kind === 'spoiler'
                      ? '▒▒▒'
                      : inline(node.children),
            )
            .join('');

    const block = (b: Block): string =>
        b.kind === 'code' ? b.value : b.kind === 'quote' ? b.blocks.map(block).join('\n') : inline(b.inline);

    return parseMessage(body).map(block).join('\n');
}

/* ------------------------------------------------------------ the composer's helpers */

export interface Edit {
    value: string;
    from: number;
    to: number;
}

/**
 * Wrap the selection in `mark` (Ctrl+B → `**`), or take the marks off when it is already
 * wrapped. With nothing selected, the marks are inserted and the caret lands between them.
 */
export function toggleWrap(value: string, from: number, to: number, mark: string): Edit {
    const before = value.slice(0, from);
    const selected = value.slice(from, to);
    const after = value.slice(to);

    // The selection itself carries the marks: "**word**" selected.
    if (selected.length >= mark.length * 2 && selected.startsWith(mark) && selected.endsWith(mark)) {
        const inner = selected.slice(mark.length, -mark.length);

        return { value: before + inner + after, from, to: from + inner.length };
    }

    // The marks sit just outside the selection: "**[word]**".
    if (before.endsWith(mark) && after.startsWith(mark) && !(mark === '*' && before.endsWith('**') && after.startsWith('**'))) {
        return {
            value: before.slice(0, -mark.length) + selected + after.slice(mark.length),
            from: from - mark.length,
            to: to - mark.length,
        };
    }

    // Keep spaces the selection picked up outside the marks, so "**word **" never happens.
    const lead = /^\s*/u.exec(selected)?.[0] ?? '';
    const trail = /\s*$/u.exec(selected.slice(lead.length))?.[0] ?? '';
    const core = selected.slice(lead.length, selected.length - trail.length);
    const start = before.length + lead.length + mark.length;

    return {
        value: before + lead + mark + core + mark + trail + after,
        from: start,
        to: start + core.length,
    };
}

/** Prefix every selected line with `prefix` ("> " for a quote, "# " for a heading), or take it off. */
export function toggleLinePrefix(value: string, from: number, to: number, prefix: string): Edit {
    const lineStart = value.lastIndexOf('\n', from - 1) + 1;
    const nextBreak = value.indexOf('\n', to);
    const lineEnd = nextBreak === -1 ? value.length : nextBreak;
    const lines = value.slice(lineStart, lineEnd).split('\n');
    const all = lines.every((line) => line.startsWith(prefix));
    const changed = lines.map((line) => (all ? line.slice(prefix.length) : prefix + line)).join('\n');

    return {
        value: value.slice(0, lineStart) + changed + value.slice(lineEnd),
        from: lineStart,
        to: lineStart + changed.length,
    };
}

/** A code block around the selected lines. */
export function wrapCodeBlock(value: string, from: number, to: number): Edit {
    const selected = value.slice(from, to);
    const lead = from > 0 && value[from - 1] !== '\n' ? '\n' : '';
    const trail = to < value.length && value[to] !== '\n' ? '\n' : '';
    const block = `${lead}\`\`\`\n${selected}\n\`\`\`${trail}`;
    const start = from + lead.length + 4;

    return { value: value.slice(0, from) + block + value.slice(to), from: start, to: start + selected.length };
}
