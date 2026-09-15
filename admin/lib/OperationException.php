<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/OperationException.php';

// Compatibility name for existing admin operation callers and exception handlers.
class_alias(\LiteMD\OperationException::class, 'EditorOperationException');
