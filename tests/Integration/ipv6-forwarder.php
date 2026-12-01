<?php

// Test helper: forwards TCP connections from a free port on [::1] to host:port given as the first argument.
declare(strict_types=1);

$server = @stream_socket_server('tcp://[::1]:0');
if ($server === false) {
    echo "0\n";
    exit;
}
$name = (string)stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1), "\n";

$peers = [];
$streams = [];
while (true) {
    $read = [$server, ...array_values($streams)];
    $write = $except = null;
    if (stream_select($read, $write, $except, 30) < 1) {
        break;
    }
    foreach ($read as $stream) {
        if ($stream === $server) {
            $client = stream_socket_accept($server);
            $upstream = stream_socket_client('tcp://' . $argv[1]);
            $streams[(int)$client] = $client;
            $streams[(int)$upstream] = $upstream;
            $peers[(int)$client] = $upstream;
            $peers[(int)$upstream] = $client;
            continue;
        }
        if (!isset($streams[(int)$stream])) {
            continue;
        }
        $data = fread($stream, 65536);
        $peer = $peers[(int)$stream];
        if ($data === '' || $data === false) {
            foreach ([$stream, $peer] as $closing) {
                unset($streams[(int)$closing]);
                fclose($closing);
            }
            continue;
        }
        fwrite($peer, $data);
    }
}
