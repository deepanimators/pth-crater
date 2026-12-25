<?php

namespace Tests\Support;

use InvalidArgumentException;

/**
 * Tiny YAML reader for docs/api/openapi.yaml only (no symfony/yaml or ext-yaml on this stack).
 * Supported subset: whole-line comments, block maps, block lists (also `- key: value` maps), plain / single / double
 * quoted scalars, true/false/null, integers, floats, and single-line flow `[a, b]` / `{}` / `[]`.
 * NOT supported (keep the spec free of them): anchors, multi-line scalars, inline comments, tabs.
 */
class MiniYaml
{
    protected $tokens = [];
    protected $i = 0;

    public static function parse(string $yaml): array
    {
        $p = new self();
        foreach (preg_split('/\R/', $yaml) as $n => $line) {
            if (trim($line) === '' || ltrim($line)[0] === '#') {
                continue;
            }
            if (strpos($line, "\t") !== false) {
                throw new InvalidArgumentException('tabs are not allowed (line '.($n + 1).')');
            }
            $p->tokens[] = [strlen($line) - strlen(ltrim($line, ' ')), trim($line), $n + 1];
        }

        $node = $p->node($p->tokens[0][0]);
        if ($p->i < count($p->tokens)) {
            throw new InvalidArgumentException('unparsed content at line '.$p->tokens[$p->i][2]);
        }

        return $node;
    }

    protected function isItem(string $text): bool
    {
        return $text === '-' || strpos($text, '- ') === 0;
    }

    protected function node(int $indent)
    {
        return $this->isItem($this->tokens[$this->i][1]) ? $this->listNode($indent) : $this->mapNode($indent);
    }

    protected function mapNode(int $indent): array
    {
        $map = [];

        while ($this->i < count($this->tokens) && $this->tokens[$this->i][0] === $indent && ! $this->isItem($this->tokens[$this->i][1])) {
            [, $text, $line] = $this->tokens[$this->i];
            [$key, $value] = $this->split($text, $line);
            $this->i++;

            if ($value === '') {
                $next = $this->tokens[$this->i] ?? null;
                if ($next && ($next[0] > $indent || ($next[0] === $indent && $this->isItem($next[1])))) {
                    $map[$key] = $this->node($next[0]);
                } else {
                    $map[$key] = null;
                }
            } else {
                $map[$key] = $this->scalar($value, $line);
            }
        }

        return $map;
    }

    protected function listNode(int $indent): array
    {
        $list = [];

        while ($this->i < count($this->tokens) && $this->tokens[$this->i][0] === $indent && $this->isItem($this->tokens[$this->i][1])) {
            [, $text, $line] = $this->tokens[$this->i];
            $rest = trim(substr($text, 1));

            if ($rest !== '' && $this->looksLikeEntry($rest)) {
                $this->tokens[$this->i] = [$indent + 2, $rest, $line];
                $list[] = $this->mapNode($indent + 2);
            } elseif ($rest === '') {
                $this->i++;
                $list[] = $this->node($this->tokens[$this->i][0]);
            } else {
                $this->i++;
                $list[] = $this->scalar($rest, $line);
            }
        }

        return $list;
    }

    protected function looksLikeEntry(string $text): bool
    {
        if ($text[0] === '[' || $text[0] === '{') {
            return false;
        }

        return (bool) preg_match('/^(?:\'[^\']*\'|"[^"]*"|[^\s\'"][^:]*?):(?: |$)/', $text);
    }

    /** @return array{0:string,1:string} */
    protected function split(string $text, int $line): array
    {
        if (! preg_match('/^(\'[^\']*\'|"[^"]*"|[^\s\'"][^:]*?|[^\s\'"][^:]*:[^\s][^:]*?):(?: +(.*))?$/', $text, $m)) {
            throw new InvalidArgumentException("cannot parse line $line: $text");
        }

        $key = $m[1];
        if ($key !== '' && ($key[0] === "'" || $key[0] === '"')) {
            $key = substr($key, 1, -1);
        }

        return [$key, trim($m[2] ?? '')];
    }

    /** Splits "a, b: [c, d], e: 'x, y'" on top-level commas (aware of quotes and one level of brackets/braces). */
    protected function splitFlow(string $s): array
    {
        $parts = [];
        $buf = '';
        $depth = 0;
        $quote = null;

        for ($n = 0; $n < strlen($s); $n++) {
            $c = $s[$n];
            if ($quote) {
                $quote = $c === $quote ? null : $quote;
            } elseif ($c === "'" || $c === '"') {
                $quote = $c;
            } elseif ($c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ']' || $c === '}') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        $parts[] = $buf;

        return $parts;
    }

    protected function scalar(string $v, int $line)
    {
        if ($v[0] === '[' || $v[0] === '{') {
            if ($v === '[]') {
                return [];
            }
            if ($v === '{}') {
                return [];
            }
            if ($v[0] === '{' && substr($v, -1) === '}') { // flat flow map: {type: string, nullable: true}
                $out = [];
                foreach ($this->splitFlow(trim(substr($v, 1, -1))) as $pair) {
                    if (! preg_match('/^\s*([^:\s]+):\s*(.*?)\s*$/', $pair, $m)) {
                        throw new InvalidArgumentException("bad flow map on line $line");
                    }
                    $out[$m[1]] = $this->scalar($m[2], $line);
                }

                return $out;
            }
            if ($v[0] === '[' && substr($v, -1) === ']') {
                $inner = trim(substr($v, 1, -1));

                return $inner === '' ? [] : array_map(function ($s) use ($line) {
                    return $this->scalar(trim($s), $line);
                }, $this->splitFlow($inner));
            }
            throw new InvalidArgumentException("unsupported flow collection on line $line");
        }
        if ($v[0] === "'" && substr($v, -1) === "'") {
            return str_replace("''", "'", substr($v, 1, -1));
        }
        if ($v[0] === '"' && substr($v, -1) === '"') {
            return stripcslashes(substr($v, 1, -1));
        }
        if ($v === 'true' || $v === 'false') {
            return $v === 'true';
        }
        if ($v === 'null' || $v === '~') {
            return null;
        }
        if (preg_match('/^-?\d+$/', $v)) {
            return (int) $v;
        }
        if (preg_match('/^-?\d+\.\d+$/', $v)) {
            return (float) $v;
        }

        return $v;
    }
}
