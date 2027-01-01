<?php namespace Renick\Matomo\Classes;

use RuntimeException;

/**
 * No report this time. The text is translated and may be shown and logged: it never contains the token, nor what Matomo answered.
 */
class MatomoException extends RuntimeException
{
    private string $reason = '';
    private array $replace = [];

    /** @param string $reason key below lang.error */
    public static function because(string $reason, array $replace = []): self
    {
        $exception = new self((string) trans('renick.matomo::lang.error.' . $reason, $replace));
        $exception->reason = $reason;
        $exception->replace = $replace;

        return $exception;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function replace(): array
    {
        return $this->replace;
    }
}
