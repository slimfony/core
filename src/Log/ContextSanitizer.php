<?php

declare(strict_types=1);

namespace Slimfony\Core\Log;

/**
 * Makes a log context safe to write: secret-looking keys are redacted, credentials inside URLs/DSNs are masked,
 * exceptions are flattened without trace arguments (arguments often hold secrets), and values are bounded.
 *
 * @internal
 */
final class ContextSanitizer
{
    private const string SECRET_KEY = '/pass|secret|token|authorization|api[-_]?key|cookie|dsn|credential|private[-_]?key|jwt|signature|session/i';
    private const int MAX_DEPTH = 5;
    private const int MAX_TEXT_BYTES = 16_384;

    /** a secret's value: quoted (also inside an escaped JSON text), or up to the next space, `&` or quote */
    private const string VALUE = '(?:\\\\"(?:[^"\\\\]|\\\\[^"])*+|"(?:[^"\\\\]|\\\\.)*+"?|\'[^\']*+\'?|[^&\s"\']++)';

    /** Each pattern is linear in the text: possessive or bounded runs, and a JWT can only start where a run of its characters starts. */
    private const array PATTERNS = [
        // scheme://user:password@ (the user may be empty, the password may contain @ and /); `:8080/` is a port, `[::1]` a host
        '#(://[^/\s:@\[]*+:)(?!\d{1,5}(?:[/?\#\s]|$))(?:[^\s@:]|:(?!//))*+@(?:[^\s/@]*+@)*+#' => '$1[redacted]@',
        // password=x, client_secret="x", {"token": "x"}, 'password' => 'x'
        '/((?:password|passwd|pwd|secret|token|api[_-]?key)[\w-]{0,32}+(?:\s?=>?|\\\\?["\']\s{0,4}(?::|=>))\s{0,4})' . self::VALUE . '/i' => '$1[redacted]',
        // password: x, X-Api-Key: x (not `token: x`: parsers write "unexpected token: x")
        '/((?:password|passwd|secret|api[_-]?key)[\w-]{0,32}+:\s{0,4})(?!\[redacted\])' . self::VALUE . '/i' => '$1[redacted]',
        '#\b(Bearer|Basic)\s+[A-Za-z0-9._~+/=-]{6,}+#i' => '$1 [redacted]',
        '#(?<![A-Za-z0-9_-])eyJ[A-Za-z0-9_-]{4,}+\.[A-Za-z0-9_-]{4,}+\.[A-Za-z0-9_-]*+#' => '[redacted jwt]',
    ];
    private const int MAX_TRACE_FRAMES = 15;

    /**
     * @param array<mixed> $context
     *
     * @return array<mixed>
     */
    public function sanitize(array $context, int $depth = 0): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            $out[$key] = match (true) {
                \is_string($key) && 1 === preg_match(self::SECRET_KEY, $key) => '[redacted]',
                $value instanceof \Throwable => $this->exception($value),
                \is_array($value) => $depth < self::MAX_DEPTH ? $this->sanitize($value, $depth + 1) : '[max depth]',
                \is_string($value) => $this->mask($value),
                null === $value || \is_scalar($value) => $value,
                $value instanceof \Stringable => $this->mask((string) $value),
                default => '[' . get_debug_type($value) . ']',
            };
        }

        return $out;
    }

    /**
     * Masks what must not be in a log line wherever it stands in a text: the password part of anything URL/DSN shaped
     * (scheme://user:password@host), the value after a secret's name (`password=x`, `"client_secret": "x"`, `X-Api-Key: x`),
     * the credential after `Bearer` or `Basic`, and anything that looks like a JWT.
     */
    public function mask(string $text): string
    {
        if (\strlen($text) > self::MAX_TEXT_BYTES) { // a log line has no use for more, and the patterns below should not run over megabytes of attacker text
            $text = substr($text, 0, self::MAX_TEXT_BYTES) . '...[' . (\strlen($text) - self::MAX_TEXT_BYTES) . ' bytes cut]';
        }

        foreach (self::PATTERNS as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text);
            if (null === $text) { // PCRE gave up: never write the unmasked text instead
                return '[text withheld: it could not be checked for secrets]';
            }
        }

        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function exception(\Throwable $e): array
    {
        $trace = [];
        foreach (\array_slice($e->getTrace(), 0, self::MAX_TRACE_FRAMES) as $frame) {
            $trace[] = ($frame['file'] ?? '?') . ':' . ($frame['line'] ?? 0) . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'];
        }

        $out = ['class' => $e::class, 'message' => $this->mask($e->getMessage()), 'file' => $e->getFile() . ':' . $e->getLine(), 'trace' => $trace];
        if (null !== $e->getPrevious()) {
            $out['previous'] = $e->getPrevious()::class . ': ' . $this->mask($e->getPrevious()->getMessage());
        }

        return $out;
    }
}
