<?php
require dirname(__DIR__) . '/homekit-mdns-sync.php';

$camera = [
    'name' => 'Example Camera', 'ip' => '10.20.20.10',
    'host' => 'example-camera.local', 'id' => '02:00:00:00:00:01'
];
$fixture = [
    '_hap._tcp.local. 10 IN PTR Example\032Camera._hap._tcp.local.',
    'Example\032Camera._hap._tcp.local. 10 IN SRV 0 0 42001 example-camera.local.',
    'Example\032Camera._hap._tcp.local. 10 IN TXT "c#=1" "ff=0" "id=02:00:00:00:00:01" "md=Example & Camera" "pv=1.1" "s#=1" "sf=0" "ci=17" "sh=example=="',
    'example-camera.local. 10 IN A 10.20.20.10'
];

function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}
function rejects($fixture, $camera, $message)
{
    try {
        parseAdvertisement($fixture, $camera);
    } catch (RuntimeException $e) {
        check(true, $message);
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $message);
}

$data = parseAdvertisement($fixture, $camera);
check($data['port'] === 42001 && count($data['metadata']) === 9, 'Valid advertisement');
$xml = serviceXml($camera, $data);
check(strpos($xml, 'Example &amp; Camera') !== false &&
      strpos($xml, '<port>42001</port>') !== false, 'XML escaping and port');

$changed = str_replace(['42001', 's#=1'], ['43002', 's#=2'], $fixture);
$next = parseAdvertisement($changed, $camera);
check($next['port'] === 43002 && $next['metadata']['s#'] === 's#=2' &&
      serviceXml($camera, $next) !== $xml, 'Restart changes port and state');

check(serviceXml($camera, parseAdvertisement($fixture, $camera)) === $xml, 'Stable XML on unchanged response');
rejects(str_replace('02:00:00:00:00:01', '02:00:00:00:00:02', $fixture), $camera, 'Wrong accessory ID');
rejects(array_slice($fixture, 0, 3), $camera, 'Missing A record');
rejects([$fixture[0], $fixture[2], $fixture[3]], $camera, 'Missing SRV record');
rejects(str_replace('10.20.20.10', '10.20.20.99', $fixture), $camera, 'Wrong IPv4 address');
rejects(str_replace('42001', '65536', $fixture), $camera, 'Out of range port');
echo "All 9 tests passed.\n";
