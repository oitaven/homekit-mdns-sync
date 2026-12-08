<?php
/*
 * HomeKit mDNS Sync 1.0.0
 * Copyright (c) 2026 Ricardo Oitavén
 * SPDX-License-Identifier: MIT
 */

function report($message, $priority = LOG_INFO)
{
    echo $message . PHP_EOL;
    openlog('homekit-mdns-sync', LOG_PID, LOG_DAEMON);
    syslog($priority, $message);
    closelog();
}

function xml($value)
{
    if (!preg_match('//u', $value) ||
        preg_match('/[\x00-\x1f\x{fffe}\x{ffff}]/u', $value)) {
        throw new RuntimeException('Invalid XML text');
    }
    return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function dnsDecode($value)
{
    return preg_replace_callback('~\x5c([0-9]{3}|.)~s', function ($m) {
        if (ctype_digit($m[1]) && strlen($m[1]) === 3) {
            if ((int)$m[1] > 255) {
                throw new RuntimeException('Invalid DNS escape');
            }
            return chr((int)$m[1]);
        }
        return $m[1];
    }, $value);
}

function parseAdvertisement(array $lines, array $camera)
{
    $records = [];
    foreach ($lines as $line) {
        $parts = preg_split('/\s+/', trim($line), 5);
        if (count($parts) !== 5 || $parts[2] !== 'IN') {
            continue;
        }
        $records[strtolower($parts[0])][$parts[3]][] = $parts[4];
    }

    $ptr = $records['_hap._tcp.local.']['PTR'] ?? [];
    if (count($ptr) !== 1) {
        throw new RuntimeException('Missing or ambiguous PTR record');
    }

    $instance = $ptr[0];
    $suffix = '._hap._tcp.local.';
    if (substr($instance, -strlen($suffix)) !== $suffix ||
        dnsDecode(substr($instance, 0, -strlen($suffix))) !== $camera['name']) {
        throw new RuntimeException('Unexpected service name');
    }

    $service = $records[strtolower($instance)] ?? [];
    $srv = $service['SRV'] ?? [];
    $txt = $service['TXT'] ?? [];
    if (count($srv) !== 1 || count($txt) !== 1) {
        throw new RuntimeException('Missing or ambiguous SRV or TXT record');
    }

    if (!preg_match('/^\d+\s+\d+\s+(\d+)\s+(\S+)$/D', $srv[0], $match)) {
        throw new RuntimeException('Invalid SRV record');
    }
    $port = (int)$match[1];
    $host = strtolower(rtrim($match[2], '.'));

    if ($port < 1 || $port > 65535 ||
        $host !== strtolower($camera['host'])) {
        throw new RuntimeException('Unexpected port or hostname');
    }
    $addresses = $records[$host . '.']['A'] ?? [];
    if (!in_array($camera['ip'], $addresses, true)) {
        throw new RuntimeException('Unexpected camera IP');
    }

    $pattern = '~"((?:[^"\x5c]|\x5c.)*)"~s';
    if (!preg_match_all($pattern, $txt[0], $matches) ||
        trim(preg_replace($pattern, '', $txt[0])) !== '') {
        throw new RuntimeException('Invalid TXT record');
    }

    $metadata = [];
    foreach ($matches[1] as $entry) {
        $value = dnsDecode($entry);
        $key = strtolower(explode('=', $value, 2)[0]);
        if ($key === '' || isset($metadata[$key])) {
            throw new RuntimeException('Invalid or duplicate TXT key');
        }
        $metadata[$key] = $value;
    }

    foreach (['id', 'c#', 's#', 'sf'] as $required) {
        if (!isset($metadata[$required])) {
            throw new RuntimeException('Missing TXT: ' . $required);
        }
    }
    if (strcasecmp($metadata['id'], 'id=' . $camera['id']) !== 0) {
        throw new RuntimeException('HomeKit identity mismatch');
    }
    ksort($metadata);
    return ['host' => $host, 'port' => $port, 'metadata' => $metadata];
}

function serviceXml(array $camera, array $data)
{
    $xml = '<!DOCTYPE service-group SYSTEM "avahi-service.dtd">' . "\n";
    $xml .= "<service-group>\n";
    $xml .= '  <name>' . xml($camera['name']) . "</name>\n";
    $xml .= "  <service protocol=\"ipv4\">\n";
    $xml .= "    <type>_hap._tcp</type>\n";
    $xml .= '    <host-name>' . xml($data['host']) . "</host-name>\n";
    $xml .= '    <port>' . $data['port'] . "</port>\n";
    foreach ($data['metadata'] as $value) {
        $xml .= '    <txt-record>' . xml($value) . "</txt-record>\n";
    }
    $xml .= "  </service>\n";
    $xml .= "</service-group>\n";
    return $xml;
}

function atomicWrite($file, $content)
{
    $tmp = tempnam(dirname($file), '.homekit-');
    if ($tmp === false) {
        throw new RuntimeException('Cannot create temporary file');
    }
    if (file_put_contents($tmp, $content) !== strlen($content) ||
        !chmod($tmp, 0644) || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Cannot update service file');
    }
}

function main(array $argv)
{
    if (count($argv) > 2 || (count($argv) === 2 && $argv[1] !== '--apply')) {
        fwrite(STDERR, "Usage: php homekit-mdns-sync.php [--apply]\n");
        return 2;
    }
    $apply = in_array('--apply', $argv, true);
    $configPath = __DIR__ . '/config.php';
    if (!is_file($configPath)) {
        fwrite(STDERR, "Missing config.php; copy and edit config.example.php.\n");
        return 2;
    }

    $config = require $configPath;
    $source = $config['source'];
    $dig = $config['dig'];
    $avahi = $config['avahi'];

    if (!filter_var($source, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ||
        !is_executable($dig) || !is_executable($avahi) ||
        empty($config['cameras'])) {
        report('Invalid configuration or missing executable', LOG_WARNING);
        return 2;
    }
    $lock = fopen('/var/run/homekit-mdns-sync.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return 1;
    }

    $failed = false;
    foreach ($config['cameras'] as $camera) {
        try {
            echo PHP_EOL . 'Camera: ' . $camera['name'] . PHP_EOL;
            if (!filter_var($camera['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                throw new RuntimeException('Invalid camera IPv4 address');
            }
            $command = escapeshellarg($dig)
                . ' -b ' . escapeshellarg($source)
                . ' ' . escapeshellarg('@' . $camera['ip'])
                . ' -p 5353 _hap._tcp.local. PTR'
                . ' +norecurse +noadflag +nocdflag +noedns'
                . ' +time=3 +tries=1 +noall +answer +additional 2>&1';
            $output = [];
            exec($command, $output, $status);
            if ($status !== 0) {
                throw new RuntimeException('DNS query failed');
            }

            $data = parseAdvertisement($output, $camera);
            $xml = serviceXml($camera, $data);
            $file = $camera['file'];
            $old = is_file($file) ? file_get_contents($file) : null;
            if ($old === false) {
                throw new RuntimeException('Cannot read existing service');
            }

            echo 'Host: ' . $data['host'] . PHP_EOL;
            echo 'Port: ' . $data['port'] . PHP_EOL;
            foreach ($data['metadata'] as $value) {
                echo $value . PHP_EOL;
            }
            if ($old === $xml) {
                echo 'OK: No changes required.' . PHP_EOL;
                continue;
            }
            if (!$apply) {
                echo 'DRY RUN: Proposed service file:' . PHP_EOL . $xml;
                continue;
            }

            atomicWrite($file, $xml);
            $reload = [];
            exec(escapeshellarg($avahi) . ' --reload 2>&1', $reload, $result);
            if ($result !== 0) {
                if ($old !== null) {
                    atomicWrite($file, $old);
                } else {
                    @unlink($file);
                }
                throw new RuntimeException('Avahi reload failed; previous file restored');
            }

            report('Updated ' . $camera['name']
                . ' - TCP ' . $data['port']
                . ' - ' . $data['metadata']['c#']
                . ' - ' . $data['metadata']['s#']);
        } catch (Throwable $e) {
            report($camera['name'] . ': ERROR: ' . $e->getMessage(), LOG_WARNING);
            $failed = true;
        }
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $failed ? 1 : 0;
}

// Allow the parser and XML generator to be imported by offline tests.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(main($argv));
}
