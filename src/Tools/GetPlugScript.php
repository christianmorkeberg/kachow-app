<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\ApiTokens;
use App\Home\GatewayScript;

/** Tool: the link to the script that goes on each Shelly smart plug so it reports its power use. The same script (and token) works on every plug. */
final class GetPlugScript implements Tool
{
    public function __construct(private ApiTokens $tokens)
    {
    }

    public function name(): string
    {
        return 'get_plug_script';
    }

    public function description(): string
    {
        return 'Gives the user a LINK to the script (it also lets the assistant switch the plug on/off, set_plug) to install on their Shelly smart plugs (each plug\'s web page → Scripts) so the plugs report their power use to the server — needed for get_plug_power. '
            . 'Use when they ask how to set up / connect / monitor the plugs. Give them the link (script_url) and the steps. NEVER paste or retype the script in the chat: chat formatting removes underscores and the script then silently '
            . 'does nothing — the link serves it as plain text. The link contains a private token; do not repeat it elsewhere.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass()];
    }

    public function execute(array $arguments, int $userId): array
    {
        $token = $this->tokens->ensure($userId, GatewayScript::SCOPE);
        $host  = $_SERVER['HTTP_HOST'] ?? 'assistant.kachow.dk';

        return [
            'script_url' => 'https://' . $host . '/api/plug-script.php?t=' . $token,
            'steps'      => 'Open script_url in a browser (it shows the script as plain text) and copy ALL of it. Then, for EACH plug: open its web page on the home network (the plug\'s IP address) → Scripts → create a new script → paste → Save → Start, and switch on "Run on startup". '
                . 'The same script goes on every plug; each names itself. The first readings show up within a minute or two. Works on Shelly Plus / Gen3 plugs (Plug S etc.), not the older Gen1 plugs.',
            'note'       => 'The link carries this user\'s private token: plugs that run it report into THIS user\'s account, so never give the link to anyone else. '
                . 'Others in the same home see these plugs without any script: the user shares "home" with them (update_connection_sharing, the same share that lets them use the lights and thermostats) and they then see and use the same plugs (use, cost, statistics, naming, switching): the plugs belong to the home, not to a person. '
                . 'There is no Settings option for it; do it through the assistant.',
        ];
    }
}
