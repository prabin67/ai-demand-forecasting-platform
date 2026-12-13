<?php

return [
    'enabled' => env('EXPLANATIONS_ENABLED', false),
    'key' => env('ANTHROPIC_API_KEY'),
    'model' => env('AI_MODEL', 'claude-haiku-5-5'),
    'url' => env('ANTHROPIC_URL', 'https://api.anthropic.com/v1/messages'),
    'timeout' => 20,
];
