# HomeKit mDNS Sync

A lightweight PHP utility for synchronising native HomeKit DNS-SD advertisements from INSTAR cameras across routed VPNs using pfSense and Avahi.

A camera may choose a new TCP port on restart and change its HomeKit TXT metadata. Instead of freezing the advertisement or bridging the networks, this utility periodically queries the camera's own mDNS responder over unicast UDP and regenerates an Avahi service file only when necessary.

## Architecture

```text
Apple Home / Home Hub -- office LAN -- pfSense (Avahi + sync + cron)
                                              |
                                      routed OpenVPN tunnel
                                              |
                                    remote LAN -- INSTAR camera
```

Discovery is published on the controller LAN. HomeKit connections and media travel directly to the camera over the existing routed network, not through this script. No Homebridge or Raspberry Pi is required.

## Status

Initial public version 1.0.0. The original implementation was tested on a pfSense / Keenetic Hero 5G / INSTAR IN-9820 4K site-to-site OpenVPN installation in December 2026. A power-cycle test showed automatic recovery of DNS-SD advertisement after a changed TCP port and state number. Manual native HomeKit live viewing was also verified. This public version separates configuration from code; it should be validated on the target installation before unattended use. HomeKit Secure Video and pfSense upgrade persistence have not been verified.

## Requirements

- pfSense with Avahi installed and enabled on the intended controller LAN(s), with publishing enabled.
- PHP CLI, BIND dig and Avahi daemon binaries (paths configurable).
- A routed, bidirectional IP path to the camera and a firewall policy allowing the necessary HomeKit traffic and unicast UDP 5353. Use a permitted source IP owned by pfSense.
- An already configured native HomeKit camera with a stable IP, hostname and accessory ID. The script does not pair devices.
- A scheduler such as the pfSense Cron package.

This is an unofficial integration, not an INSTAR, Netgate or Apple product. Apple's supported remote-access architecture uses a home hub on the camera's network; this is an alternative for routed installations.

## Quick start

1. Confirm the camera's local advertisement with macOS:

   ```sh
   dns-sd -L "Example Camera" _hap._tcp local.
   ```

2. From pfSense, test a unicast DNS query, substituting your own camera and router LAN addresses:

   ```sh
   /usr/local/bin/dig -b 10.10.10.1 @10.20.20.10 -p 5353 _hap._tcp.local. PTR +norecurse +noadflag +nocdflag +noedns +time=3 +tries=1 +noall +answer +additional
   ```

   Expect PTR, SRV, TXT and A records. The explicit source IP can be essential when tunnel firewall policies permit the office subnet but not the tunnel endpoint address. The flags avoid a firmware issue reported by INSTAR; the warning about .local is expected for this deliberate unicast query.

3. Back up your pfSense configuration and existing Avahi files. Create a root-owned directory at `/conf/homekit-mdns-sync` (mode 0700). Copy `homekit-mdns-sync.php` and `config.example.php` there and rename the latter to `config.php`. Edit the example settings to match your installation. Keep your real configuration private. Do not copy these example addresses or IDs unchanged.

4. In `/usr/local/etc/avahi/hosts`, add the camera's IP-to-hostname mapping, for example:

   ```text
   10.20.20.10 example-camera.local
   ```

   Use the actual advertised hostname, once per camera. Restart Avahi via Status > Services if needed to load the host mapping. Do not edit the pfSense-generated avahi-daemon.conf manually. Limit Avahi to trusted LANs; multicast reflection across the VPN is not needed for this solution. Avoid conflicting advertisements on the same LAN.

5. Validate and simulate:

   ```sh
   /usr/local/bin/php -l /conf/homekit-mdns-sync/homekit-mdns-sync.php
   /usr/local/bin/php /conf/homekit-mdns-sync/homekit-mdns-sync.php
   ```

   The default is a dry run. Verify the proposed XML, then apply:

   ```sh
   /usr/local/bin/php /conf/homekit-mdns-sync/homekit-mdns-sync.php --apply
   ```

   Run a second time; with unchanged camera data it should say no changes are required.

6. On the controller LAN, check DNS-SD and live video in Apple Home:

   ```sh
   dns-sd -B _hap._tcp local.
   dns-sd -L "Example Camera" _hap._tcp local.
   dns-sd -G v4 example-camera.local.
   ```

7. Install the pfSense Cron package if required. Under Services > Cron add a job as root with all five time fields set to `*` (once per minute):

   ```sh
   /usr/local/bin/php /conf/homekit-mdns-sync/homekit-mdns-sync.php --apply >/dev/null 2>&1
   ```

   For diagnosis temporarily redirect output to a root-controlled log instead. Check system logs for the tag `homekit-mdns-sync`. The script uses a lock to avoid overlapping runs.

8. With no firmware update or recording in progress, restart the camera using its supported controls. Once it is back online, verify that the published SRV port and TXT records match the direct query, and that live video returns, without manually running the script.

## Behaviour and security

- Requires one matching PTR instance, one SRV and TXT record, the expected IPv4 address, hostname and HomeKit ID.
- Copies every advertised TXT string, including dynamic c#, s# and sf. No fixed HomeKit port is assumed.
- Writes a service file atomically, reloads Avahi when the content changes, and attempts rollback if the reload command fails.
- Keeps the last valid file on query/validation failures; this can leave a stale advertisement during an outage, but it does not invent data.
- The DNS response is not cryptographically authenticated; identity matching is a sanity check, not an authentication mechanism. Use trusted networks and appropriate VPN/firewall rules.
- Each camera must have its own unambiguous service name, hostname, ID, IP and output path. Update the private config and host mapping if any of these change. Multi-camera configuration is supported in code but has not been field-tested.
- HomeKit may negotiate other ports, including a dynamic HomeKit Data Stream port for Secure Video. Do not expose camera ports to the Internet or broadly relax firewall policy to make discovery work.
- The normal pfSense XML backup does not guarantee restoration of custom scripts or Avahi files. Back up the script, private configuration, Avahi hosts and service files separately. Verify after reboots and upgrades. A fixed port alone would not solve dynamic TXT metadata.
- Syslog records updates and failures; ordinary successful polls are silent when stdout is redirected. Repeated outages can produce repeated warning messages.

## Tests

```sh
php -l homekit-mdns-sync.php
php tests/parser-test.php
```

The parser tests use fictional DNS fixtures and do not contact a camera or modify Avahi. Validate the integration separately on your own pfSense.

## Rollback

Disable the Cron job first. Restore backed-up Avahi host and service files (or remove only the entries created for this integration), then restart Avahi and verify other LAN services. No changes to the camera's HomeKit pairing are required.

## Acknowledgements

Developed by Ricardo Oitavén in collaboration with ChatGPT, with valuable technical guidance from INSTAR's support and firmware engineering teams. INSTAR explained the dynamic HomeKit port and TXT records and the firmware's DNS header flag handling, making this solution possible.

Licensed under MIT.
