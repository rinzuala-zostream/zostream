#!/usr/bin/env python3
"""Read selected runtime/cache statistics from a local PHP-FPM Unix socket.

No public PHP endpoint, credentials, application bootstrap, or config changes.
The short-lived PHP probe is created outside public/ and removed on completion.
Run from the project root as a user allowed to access the FPM Unix socket.
"""

import argparse
import json
import os
from pathlib import Path
import socket
import struct
import tempfile


PROBE = r'''<?php
header('Content-Type: application/json');
$status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
$statistics = is_array($status) ? ($status['opcache_statistics'] ?? []) : [];
$ini = [];
foreach (['opcache.enable', 'opcache.memory_consumption', 'opcache.max_accelerated_files',
          'opcache.interned_strings_buffer', 'opcache.validate_timestamps',
          'opcache.revalidate_freq', 'opcache.file_update_protection',
          'opcache.restrict_api', 'realpath_cache_size', 'realpath_cache_ttl',
          'xdebug.mode', 'auto_prepend_file'] as $key) {
    $ini[$key] = ini_get($key);
}
echo json_encode([
    'php_version' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'loaded_ini' => php_ini_loaded_file(),
    'ini' => $ini,
    'xdebug_loaded' => extension_loaded('xdebug'),
    'pcov_loaded' => extension_loaded('pcov'),
    'opcache_status_available' => is_array($status),
    'opcache_enabled' => $status['opcache_enabled'] ?? null,
    'cache_full' => $status['cache_full'] ?? null,
    'restart_pending' => $status['restart_pending'] ?? null,
    'restart_in_progress' => $status['restart_in_progress'] ?? null,
    'memory_usage' => $status['memory_usage'] ?? null,
    'interned_strings_usage' => $status['interned_strings_usage'] ?? null,
    'statistics' => array_intersect_key($statistics, array_flip([
        'num_cached_scripts', 'num_cached_keys', 'max_cached_keys', 'hits',
        'misses', 'opcache_hit_rate', 'oom_restarts', 'hash_restarts',
        'manual_restarts', 'start_time', 'last_restart_time',
    ])),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
'''


def frame(kind, body=b''):
    return struct.pack('!BBHHBB', 1, kind, 1, len(body), 0, 0) + body


def length(size):
    return bytes([size]) if size < 128 else struct.pack('!I', size | 0x80000000)


def parameters(values):
    result = bytearray()
    for name, value in values.items():
        name, value = name.encode(), value.encode()
        result.extend(length(len(name)) + length(len(value)) + name + value)
    return bytes(result)


def receive_exact(connection, size):
    chunks = bytearray()
    while len(chunks) < size:
        chunk = connection.recv(size - len(chunks))
        if not chunk:
            raise RuntimeError('PHP-FPM closed the connection before the response completed.')
        chunks.extend(chunk)
    return bytes(chunks)


def inspect(project, socket_path):
    framework = project / 'storage/framework'
    if not framework.is_dir():
        raise RuntimeError('Run from the project root, or pass --project /var/www/zostream.in.')
    descriptor, filename = tempfile.mkstemp(prefix='.fpm-runtime-', suffix='.php', dir=framework)
    probe_path = Path(filename)
    try:
        with os.fdopen(descriptor, 'w') as probe:
            probe.write(PROBE)
        probe_path.chmod(0o644)
        values = {
            'GATEWAY_INTERFACE': 'CGI/1.1', 'SERVER_PROTOCOL': 'HTTP/1.1',
            'REQUEST_METHOD': 'GET', 'SCRIPT_FILENAME': str(probe_path),
            'SCRIPT_NAME': '/__private_fpm_runtime_probe.php',
            'REQUEST_URI': '/__private_fpm_runtime_probe.php', 'QUERY_STRING': '',
            'SERVER_NAME': 'localhost', 'SERVER_ADDR': '127.0.0.1',
            'REMOTE_ADDR': '127.0.0.1', 'SERVER_PORT': '80',
            'CONTENT_LENGTH': '0', 'REDIRECT_STATUS': '200',
        }
        output, errors = bytearray(), bytearray()
        with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as connection:
            connection.settimeout(15)
            connection.connect(str(socket_path))
            connection.sendall(
                frame(1, struct.pack('!HB5x', 1, 0))
                + frame(4, parameters(values)) + frame(4) + frame(5)
            )
            while True:
                version, kind, request_id, size, padding, _ = struct.unpack(
                    '!BBHHBB', receive_exact(connection, 8)
                )
                if version != 1 or request_id != 1:
                    raise RuntimeError('Unexpected FastCGI response header.')
                body = receive_exact(connection, size)
                receive_exact(connection, padding)
                if kind == 6:
                    output.extend(body)
                elif kind == 7:
                    errors.extend(body)
                elif kind == 3:
                    break
        _, separator, body = bytes(output).partition(b'\r\n\r\n')
        if not separator:
            raise RuntimeError('No CGI response headers. ' + errors.decode(errors='replace')[:1000])
        result = json.loads(body)
        result['public_user_ini_exists'] = (project / 'public/.user.ini').exists()
        result['probe_scope'] = 'same FPM pool; directory-specific public/.user.ini may differ'
        return result
    finally:
        probe_path.unlink(missing_ok=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--project', type=Path, default=Path.cwd())
    parser.add_argument('--socket', type=Path, default=Path('/run/php/php8.4-fpm.sock'))
    args = parser.parse_args()
    try:
        print(json.dumps(inspect(args.project.resolve(), args.socket), indent=2))
    except (OSError, RuntimeError, ValueError) as error:
        parser.exit(1, str(error) + '\n')
