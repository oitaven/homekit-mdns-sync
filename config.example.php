<?php
// Copy to config.php and replace all example values with your own.
// Keep config.php private and root-owned. Do not commit it.
return [
    'source' => '10.10.10.1',
    'dig' => '/usr/local/bin/dig',
    'avahi' => '/usr/local/sbin/avahi-daemon',
    'cameras' => [
        [
            'name' => 'Example Camera',
            'ip' => '10.20.20.10',
            'host' => 'example-camera.local',
            'id' => '02:00:00:00:00:01',
            'file' => '/usr/local/etc/avahi/services/example-camera.service'
        ]
    ]
];
