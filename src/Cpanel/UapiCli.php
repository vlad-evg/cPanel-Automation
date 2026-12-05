<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * UAPI through cPanel's uapi command, for runs outside a page (the account job, the command line).
 * The command is started directly, without a shell, as the account that runs the plugin.
 */
final class UapiCli implements Uapi
{
    public function __construct(private readonly string $binary = '/usr/local/cpanel/bin/uapi', private readonly int $timeout = 120)
    {
    }

    public function call(string $module, string $function, array $arguments = []): mixed
    {
        $call = $module . '::' . $function;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $module) || !preg_match('/^[A-Za-z0-9_]+$/', $function)) {
            throw new \InvalidArgumentException('Invalid UAPI call name.');
        }
        $command = [$this->binary, '--output=json', $module, $function];
        foreach ($arguments as $name => $value) {
            if (!preg_match('/^[A-Za-z0-9_.-]+$/', (string)$name)) {
                throw new \InvalidArgumentException('Invalid UAPI argument name.');
            }
            // the command expects values URI-encoded
            $command[] = $name . '=' . rawurlencode(is_bool($value) ? (string)(int)$value : (string)$value);
        }

        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new UapiException($call, [], 'cPanel could not be reached (the uapi command did not start).');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out      = '';
        $deadline = microtime(true) + $this->timeout;
        while (true) {
            $out   .= (string)stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                $out .= (string)stream_get_contents($pipes[1]);
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                throw new UapiException($call, [], 'cPanel did not answer ' . $call . ' in time.');
            }
            usleep(20000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $answer = json_decode($out, true);

        return UapiException::unwrap($call, is_array($answer) ? ($answer['result'] ?? null) : null);
    }
}
