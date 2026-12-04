<?php

namespace App\Support;

use App\Models\TicketAgent;
use RuntimeException;

class HermesSetupCommand
{
    public static function forAgent(TicketAgent $agent): string
    {
        [$installer, $installerHash] = self::asset('install.sh');
        [$worker, $workerHash] = self::asset('worker.py');
        [$runtime, $runtimeHash] = self::asset('runtime.py');

        return sprintf(<<<'COMMAND'
            (
                set -eu
                umask 077
                setup_file=$(mktemp)
                trap 'rm -f -- "$setup_file"' EXIT
                curl --disable --fail --silent --show-error --proto '=https' --tlsv1.2 --connect-timeout 10 --max-time 60 --output "$setup_file" %s
                printf '%%s  %%s\n' %s "$setup_file" | sha256sum --check --quiet
                bash "$setup_file" \
                    --api-base %s --agent-id %d --checkout "$(pwd -P)" \
                    --worker-url %s --worker-sha256 %s \
                    --runtime-url %s --runtime-sha256 %s
            )
            COMMAND,
            $installer,
            $installerHash,
            escapeshellarg(route('agent.v1.status')),
            $agent->getKey(),
            $worker,
            $workerHash,
            $runtime,
            $runtimeHash,
        );
    }

    /** @return array{string, string} */
    private static function asset(string $file): array
    {
        $path = 'hermes/'.$file;
        $hash = hash_file('sha256', public_path($path));

        if ($hash === false) {
            throw new RuntimeException('The Hermes setup files are incomplete.');
        }

        return [escapeshellarg(url($path).'?v='.$hash), escapeshellarg($hash)];
    }
}
