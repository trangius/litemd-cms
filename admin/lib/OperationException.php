<?php

declare(strict_types=1);

// An operation failure; the API boundary maps its status and context to HTTP.
final class EditorOperationException extends RuntimeException
{
    public int $status;
    public string $context;

    public function __construct(string $message, int $status = 400, string $context = '')
    {
        parent::__construct($message);
        $this->status = $status;
        $this->context = $context;
    }
}
