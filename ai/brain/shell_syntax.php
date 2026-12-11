<?php

/**
 * Mentora Brain shell: reading a command line (tokenizer + parser).
 *
 * Built the way build-your-own-shell (github.com/tokenrove/build-your-own-shell) advises: a real
 * tokenizer and parser from the start, not splitting on spaces, so quoting and operators work.
 *
 *   word            echo hello          "double $quotes"     'single $quotes'     back\ slash
 *   variables       $name  ${name}  $?   (expanded when the command runs; not inside '...')
 *   lists           a ; b     a && b     a || b     ! a
 *   pipes           a | b              (b reads a's output)
 *   redirection     a > file   a >> file   a < file
 *   comments        # to the end of the line
 *
 * A word is a list of parts: ['lit', text] or ['var', name], plus whether any of it was quoted.
 */

declare(strict_types=1);

/** The line isn't finished (open quote, trailing \, && / || / |): the shell reads another line. */
final class MentoraShellIncomplete extends Exception
{
    public function __construct(public string $reason)
    {
        parent::__construct($reason);
    }
}

final class MentoraShellSyntaxError extends Exception
{
}

/**
 * Tokens of a command line: ['op', ';'|'&&'|'||'|'|'|'>'|'>>'|'<'] or ['word', parts, quoted].
 * @throws MentoraShellIncomplete|MentoraShellSyntaxError
 */
function mentora_shell_lex(string $line): array
{
    $tokens = [];
    $word = null;
    $length = strlen($line);
    $flush = static function () use (&$word, &$tokens): void {
        if ($word !== null) {
            $tokens[] = ['word', $word['parts'], $word['quoted']];
            $word = null;
        }
    };
    $literal = static function (string $text) use (&$word): void {
        $word ??= ['parts' => [], 'quoted' => false];
        $last = count($word['parts']) - 1;
        if ($last >= 0 && $word['parts'][$last][0] === 'lit') {
            $word['parts'][$last][1] .= $text;
        } else {
            $word['parts'][] = ['lit', $text];
        }
    };
    // $name, ${name}, $? at $i (pointing at '$'): adds the part, returns the index after it.
    $variable = static function (int $i) use ($line, $length, &$word, $literal): int {
        $next = $line[$i + 1] ?? '';
        if ($next === '?') {
            $word ??= ['parts' => [], 'quoted' => false];
            $word['parts'][] = ['var', '?'];

            return $i + 2;
        }
        if ($next === '{') {
            $close = strpos($line, '}', $i + 2);
            if ($close === false) {
                throw new MentoraShellSyntaxError('missing } after ${');
            }
            $name = substr($line, $i + 2, $close - $i - 2);
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*|\?)$/', $name)) {
                throw new MentoraShellSyntaxError('bad variable name ${' . $name . '}');
            }
            $word ??= ['parts' => [], 'quoted' => false];
            $word['parts'][] = ['var', $name];

            return $close + 1;
        }
        if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $line, $match, 0, $i + 1)) {
            $word ??= ['parts' => [], 'quoted' => false];
            $word['parts'][] = ['var', $match[0]];

            return $i + 1 + strlen($match[0]);
        }
        $literal('$');

        return $i + 1;
    };

    $i = 0;
    while ($i < $length) {
        $c = $line[$i];
        if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
            $flush();
            $i++;
        } elseif ($c === '#' && $word === null) {
            break;
        } elseif ($c === '\\') {
            if ($i + 1 >= $length) {
                throw new MentoraShellIncomplete('backslash');
            }
            $literal($line[$i + 1]);
            $word['quoted'] = true;
            $i += 2;
        } elseif ($c === "'") {
            $close = strpos($line, "'", $i + 1);
            if ($close === false) {
                throw new MentoraShellIncomplete('quote');
            }
            $literal(substr($line, $i + 1, $close - $i - 1));
            $word['quoted'] = true;
            $i = $close + 1;
        } elseif ($c === '"') {
            $word ??= ['parts' => [], 'quoted' => false];
            $word['quoted'] = true;
            $literal('');
            $i++;
            while (true) {
                if ($i >= $length) {
                    throw new MentoraShellIncomplete('quote');
                }
                $d = $line[$i];
                if ($d === '"') {
                    $i++;
                    break;
                }
                if ($d === '\\' && in_array($line[$i + 1] ?? '', ['"', '\\', '$'], true)) {
                    $literal($line[$i + 1]);
                    $i += 2;
                } elseif ($d === '$') {
                    $i = $variable($i);
                } else {
                    $literal($d);
                    $i++;
                }
            }
        } elseif ($c === '$') {
            $i = $variable($i);
        } elseif ($c === ';') {
            $flush();
            $tokens[] = ['op', ';'];
            $i++;
        } elseif ($c === '&') {
            if (($line[$i + 1] ?? '') !== '&') {
                throw new MentoraShellSyntaxError('background jobs (&) aren’t supported; use && to run a command after another succeeds');
            }
            $flush();
            $tokens[] = ['op', '&&'];
            $i += 2;
        } elseif ($c === '|') {
            $flush();
            $double = ($line[$i + 1] ?? '') === '|';
            $tokens[] = ['op', $double ? '||' : '|'];
            $i += $double ? 2 : 1;
        } elseif ($c === '>') {
            $flush();
            $double = ($line[$i + 1] ?? '') === '>';
            $tokens[] = ['op', $double ? '>>' : '>'];
            $i += $double ? 2 : 1;
        } elseif ($c === '<') {
            $flush();
            $tokens[] = ['op', '<'];
            $i++;
        } else {
            $literal($c);
            $i++;
        }
    }
    $flush();

    $last = end($tokens);
    if ($last && $last[0] === 'op' && in_array($last[1], ['&&', '||', '|'], true)) {
        throw new MentoraShellIncomplete('operator');
    }

    return $tokens;
}

/** The plain text of a word if it has no variables and no quotes (to spot `!` and NAME=VALUE), else null. */
function mentora_shell_bare_word(array $token): ?string
{
    if ($token[0] !== 'word' || $token[2] || count($token[1]) !== 1 || $token[1][0][0] !== 'lit') {
        return null;
    }

    return $token[1][0][1];
}

/**
 * Parse tokens into a list: [['connector' => null|';'|'&&'|'||', 'pipeline' => ['negate' => bool,
 * 'commands' => [['words' => [token, ...], 'redirects' => [['op', token], ...]], ...]]], ...]
 * @throws MentoraShellSyntaxError
 */
function mentora_shell_parse(array $tokens): array
{
    $position = 0;
    $count = count($tokens);
    $near = static fn(int $at): string => 'syntax error near ' . (isset($tokens[$at]) ? '‘' . ($tokens[$at][0] === 'op' ? $tokens[$at][1] : 'word') . '’' : 'end of line');

    $command = static function () use (&$position, $tokens, $count, $near): array {
        $words = [];
        $redirects = [];
        while ($position < $count) {
            $token = $tokens[$position];
            if ($token[0] === 'word') {
                $words[] = $token;
                $position++;
            } elseif (in_array($token[1], ['>', '>>', '<'], true)) {
                $target = $tokens[$position + 1] ?? null;
                if (!$target || $target[0] !== 'word') {
                    throw new MentoraShellSyntaxError('expected a file name after ' . $token[1]);
                }
                $redirects[] = [$token[1], $target];
                $position += 2;
            } else {
                break;
            }
        }
        if (!$words && !$redirects) {
            throw new MentoraShellSyntaxError($near($position));
        }

        return ['words' => $words, 'redirects' => $redirects];
    };

    $list = [];
    $connector = null;
    while ($position < $count) {
        $negate = false;
        if (mentora_shell_bare_word($tokens[$position]) === '!') {
            $negate = true;
            $position++;
        }
        $commands = [$command()];
        while ($position < $count && $tokens[$position] === ['op', '|']) {
            $position++;
            $commands[] = $command();
        }
        $list[] = ['connector' => $connector, 'pipeline' => ['negate' => $negate, 'commands' => $commands]];
        if ($position >= $count) {
            break;
        }
        $token = $tokens[$position];
        if ($token[0] !== 'op' || !in_array($token[1], [';', '&&', '||'], true)) {
            throw new MentoraShellSyntaxError($near($position));
        }
        $connector = $token[1];
        $position++;
        if ($connector === ';' && $position >= $count) {
            break; // a trailing ; is fine
        }
        if ($position >= $count) {
            throw new MentoraShellSyntaxError($near($position));
        }
    }

    return $list;
}
