<?php

declare(strict_types=1);

// FrankenPHP defines frankenphp_handle_request() in its classic mode too, where calling it throws. This stand-in does the same,
// so a test can see what code does there. $GLOBALS['slimfony_frankenphp_stub_message'] changes what it throws.
if (!function_exists('frankenphp_handle_request')) {
    /**
     * @param callable(): void $handler
     */
    function frankenphp_handle_request(callable $handler): bool // @phpstan-ignore function.unusedParameter (the signature of the real function)
    {
        $message = $GLOBALS['slimfony_frankenphp_stub_message'] ?? 'frankenphp_handle_request() called while not in worker mode';
        throw new RuntimeException(is_string($message) ? $message : '');
    }
}
