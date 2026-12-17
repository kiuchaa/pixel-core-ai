<?php

declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/AiEditorRole.php';

PixelCoreAi\AiEditorRole::remove();