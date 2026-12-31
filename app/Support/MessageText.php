<?php

namespace App\Support;

/**
 * Polish 047: a message's words without its Discord-style formatting marks, for every place
 * that shows a message as one line of plain text — the chat list, a reply's quote, the
 * announcement strip, search snippets and the popup on a phone.
 *
 * The full parser lives in resources/js/Components/Messages/markdown.ts, which draws the
 * message itself; this is the same set of marks, taken off. A spoiler stays hidden (▒▒▒).
 *
 * Marks work around words, never inside one, so a password is shown as it was typed. The rules are
 * markdown.ts's `mayOpen`, `mayClose` and `BEFORE_ESCAPE`; a change to one is a change to both.
 */
final class MessageText
{
    /** Before a style: the start, a space, an opening bracket or quote, then any other marks. */
    private const OPENS = '(?:^|[\s(\[{"\'“‘«\/:,;–—-])[*_~|]*?\K';

    /** After a single mark: only closing punctuation, "'s" or a Bengali ending up to the next space. */
    private const CLOSES_SINGLE = '(?=(?:[\'’]\p{Latin}++|[*_~|`.,!?;:…।()\[\]{}"\'“”‘’«»\/–—-]|\p{Bengali}|\p{Extended_Pictographic}|\x{FE0F}|\x{E000}\d+\x{E001})*+(?:\s|\z))';

    /** After a double mark: the next character alone. */
    private const CLOSES_DOUBLE = '(?=[*_~|]*(?:\s|\z|\.(?![\p{L}\p{N}])|[`,!?;:…।()\[\]{}"\'“”‘’«»\/–—-]|\p{Bengali}|\p{Extended_Pictographic}))';

    public static function plain(string $body): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $body);

        // Code first: what is inside a code block or `code` is shown exactly as typed.
        $codes = [];
        $keep = function (string $value) use (&$codes): string {
            $codes[] = $value;

            return "\u{E000}".(count($codes) - 1)."\u{E001}";
        };

        $text = (string) preg_replace_callback('/```[\w+#.-]*\n?(.*?)\n?```/su', fn ($m) => $keep($m[1]), $text);
        $text = (string) preg_replace_callback('/'.self::OPENS.'`([^`\n]+)`'.self::CLOSES_DOUBLE.'/u', fn ($m) => $keep($m[1]), $text);

        // Escaped marks stay as the mark itself, from the first one at the start of a word on.
        if (preg_match('/(?:^|[\s(\[{"\'“‘«*_~|])\K\\\\[\\\\*_~|`#>]/u', $text, $first, PREG_OFFSET_CAPTURE) === 1) {
            $from = $first[0][1];
            $text = substr($text, 0, $from)
                .preg_replace_callback('/\\\\([\\\\*_~|`#>])/u', fn ($m) => $keep($m[1]), substr($text, $from));
        }

        // Line starts: headings and quotes.
        $text = (string) preg_replace('/^#{1,3} (?=\S)/mu', '', $text);
        $text = (string) preg_replace('/^>(?: |$)/mu', '', $text);

        $text = (string) preg_replace('/'.self::OPENS.'\|\|(?!\s)(.+?)(?<!\s)\|\|'.self::CLOSES_DOUBLE.'/su', '▒▒▒', $text);

        foreach (['\*\*', '__', '~~'] as $mark) {
            $text = (string) preg_replace('/'.self::OPENS.$mark.'(?!\s)(.+?)(?<!\s)'.$mark.self::CLOSES_DOUBLE.'/su', '$1', $text);
        }

        $text = (string) preg_replace('/'.self::OPENS.'(?<!\*)\*(?![\s*])(.+?)(?<![\s*])\*(?!\*)'.self::CLOSES_SINGLE.'/su', '$1', $text);
        $text = (string) preg_replace('/'.self::OPENS.'_(?!\s)(.+?)(?<!\s)_'.self::CLOSES_SINGLE.'/su', '$1', $text);

        return (string) preg_replace_callback('/\x{E000}(\d+)\x{E001}/u', fn ($m) => $codes[(int) $m[1]] ?? '', $text);
    }
}
