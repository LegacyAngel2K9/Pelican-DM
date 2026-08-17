<?php

declare(strict_types=1);

namespace App\HTTP;

use JsonException;

final class ServerSentEventEncoder
{
    /** @param array{job:array<string,mixed>,steps:list<array<string,mixed>>,logs:list<array<string,mixed>>,cursor:int,terminal:bool,generated_at:string} $batch */
    public function encode(array $batch): string
    {
        $output = "retry: 1500\n\n";

        foreach ($batch['logs'] as $log) {
            $output .= $this->event('log', $log, (int) $log['sequence']);
        }

        $output .= $this->event('snapshot', [
            'job'          => $batch['job'],
            'steps'        => $batch['steps'],
            'cursor'       => $batch['cursor'],
            'terminal'     => $batch['terminal'],
            'generated_at' => $batch['generated_at'],
        ]);

        if ($batch['terminal']) {
            $output .= $this->event('terminal', [
                'status' => $batch['job']['status'],
                'cursor' => $batch['cursor'],
            ]);
        } else {
            $output .= ': heartbeat ' . $batch['generated_at'] . "\n\n";
        }

        return $output;
    }

    /** @param array<string,mixed> $data */
    private function event(string $name, array $data, ?int $id = null): string
    {
        try {
            $json = json_encode(
                $data,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            );
        } catch (JsonException) {
            $json = '{"message":"Event data could not be encoded."}';
        }

        return ($id === null ? '' : 'id: ' . $id . "\n")
            . 'event: ' . $name . "\n"
            . 'data: ' . $json . "\n\n";
    }
}
