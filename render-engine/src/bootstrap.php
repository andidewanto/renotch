<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/Env.php';
require_once $root . '/src/Ruleset.php';
require_once $root . '/src/MarkerDetector.php';
require_once $root . '/src/PromptCompiler.php';
require_once $root . '/src/OpenAIImageClient.php';
require_once $root . '/src/JobStore.php';

Env::load($root . '/.env');
$limit = Env::get('MEMORY_LIMIT', '512M');
if ($limit) {
    ini_set('memory_limit', $limit);
}

return [
    'root' => $root,
    'public' => $root . '/public',
    'config' => $root . '/config/render-rules.json',
    'storage' => $root . '/storage',
];
