# TCPLightingWebInterface 
Creating a local web interface to work with the 'Connected by TCP' bulbs.

See the fleshed out Wiki: https://github.com/bren1818/TCPLightingWebInterface/wiki

The goal of this project is to re-create and improve upon the web interface which was used to control the Connected by TCP bulbs. The web interface was removed and the 'Connected by TCP' line was discontinued, leaving people with the bulbs out of luck, myself included.

After doing some reading, de-compiling the Android source code and the bridge firmware, reverse engineering and some time, I have put together this simple PHP web interface with a GUI that can be used to control the Connected by TCP bulbs. This interface should work with the latest bridge firmware, and the previous version of the firmware  as well. All that needs to be done is modifying some strings in the include.php file. This can also be used with IFTTT via web hook commands issued to the API.php

The web application will walk you through creating a token (if required) and then present you with an interface showing you your currently setup rooms, devices and bulbs.

Devices, individual lights, or rooms can be turned on or off by the web interface or dimmed.

###

- Readme below created by Open Code. See notes regarding enabling the MQTT broker.
- If you use Home Assistant this will allow you to add your TCP bulbs to Home Assitant by MQTT
- If you also use Alexa at home, I highly recommend setting up: https://github.com/hobbyquaker/mqtt2matter which will discover Home Assitant, and then you can expose the TCP lights (or rooms / fixtures) to Alexa. 
- This project is still largely human code, but has been augmented and cross pollinated with some Open Code assistance.

### PHP lighting objects

Including `include.php` creates `$bridge` using the configured token and HTTP transport.
`$bridge->getState()` returns the API snapshot. `rooms()` and `lights()` each
read the bridge once and return objects keyed by bridge ID. Use the lights
on a room to work with the same snapshot:

```php
require 'include.php';
$rooms = $bridge->rooms();
foreach ($rooms as $room) {
    foreach ($room->lights as $light) {
        echo $light->data['name'].' '.$light->brightness()."%\n";
    }
}
```

Both targets support `turnOn()`, `turnOff()`, `dim(50)`, `dimBy(10)`,
`brightenBy(10)` and `rename('New name')`. Fetch a fresh snapshot after
changes from other controllers. `Scene` supports `run('run')`, `run('on')`,
`run('off')`, `state()`, `save()` and `delete()`.

Run `php tests/bridge.php` with SimpleXML enabled to check the model without
connecting to hardware. The dashboard serves jQuery 4.1.0, jQuery UI 1.14.2,
Touch Punch and the timepicker locally. Deploy the complete `js` and `css`
directories alongside the PHP files.

Please see Wiki for Bridge commands and setup on a Raspberry Pi

### Apache access protection

Configuration values (including the timezone and MQTT settings) are stored in
the `.env` file in the application directory.

Deploy both `.htaccess` and `logs/.htaccess` with Apache 2.4 and enable
`AllowOverride AuthConfig` (or `All`) for the application directory. These
rules block direct HTTP access to `.env` files, `tcp.ip`, `*.token` files and
the entire `logs/` directory, including subdirectories. PHP can still read
and write them.
If you recreate `logs/`, restore its `.htaccess` too. Other web servers
need equivalent access rules.

#Scheduler

I have created an interface where you can create a schedule for devices to turn on or off or dim depending on day of week and time of day. If you plan on using this, I recommend setting up an event which runs every minute and executes the runSchedule.bat file. You may need to edit this file to match your setup. - documentation to come in the wiki

I really hope you enjoy this project and it works well for you!

#Home Assistant

The PHP MQTT broker in `MQTTListener.php` speaks MQTT 5.0 and 3.1.1 over WebSockets and publishes Home Assistant MQTT Discovery messages.

1. Configure Apache's listener and WebSocket reverse proxy as described below, then start the broker (open `MQTTListener.php` in a browser or run `php MQTTListener.php --start`).
2. In Home Assistant go to **Settings -> Devices & services -> MQTT** (or **Add Integration -> MQTT** for a new setup).
3. Use broker `<this server's IP>` (for example `192.168.1.TCP`), port `1883`, transport **WebSockets**, WebSocket path `/mqtt`, and MQTT protocol **5**. Enable **Advanced Mode** in your Home Assistant profile to see the transport, path and protocol fields. Username/password can stay empty unless `MQTT_USERNAME` is set in `.env`.
4. Submit/reconfigure and restart Home Assistant if it still shows the old MQTT 3.1.1 protocol warning. The broker is reachable at `ws://<host>:1883/mqtt` (and `ws://<host>/mqtt` through port 80).

Rooms and devices are announced as MQTT lights (`homeassistant/light/tcplighting_room_<id>/config` and `homeassistant/light/tcplighting_device_<id>/config`) and appear automatically under the MQTT integration as the **TCP Lighting** device. Naming formats are:
- Rooms: `TCP - <Room Name> (<Room Color>)`
- Devices: `TCP - <Room Name> - <Device Name>`
- Light Fixtures: `TCP - Fixture - <Fixture Name> (<Fixture Device Count>)`
- Fixture devices: `TCP - <Fixture Name> (<Fixture Device Count>) -> <Device Name>`

Light Fixture component bulbs are also announced as device lights using their own device ID. State topics are `tcplighting/state/rooms/<id>` and `tcplighting/state/devices/<id>`; broker availability is `tcplighting/status`, per-device availability is `tcplighting/status/devices/<id>`, and per-room availability is `tcplighting/status/rooms/<id>` (a room is marked offline when all of its devices are offline). Discovery can be tuned with `MQTT_DISCOVERY_ENABLED`, `MQTT_DISCOVERY_PREFIX` and `MQTT_DISCOVERY_INTERVAL` in `.env` (or before `MQTTListener.php` loads the defaults).

### Broker not listening: Apache / XAMPP setup

The stopped status page also shows this guidance. There are two separate listeners:

* **PHP worker:** `127.0.0.1:8090`, serving WebSocket path `/mqtt`.
* **Apache:** port `80` for the website and optionally `1883` for Home Assistant,
  forwarding WebSocket requests to the worker. Port `1883` here is **not raw MQTT**.

If the page says the worker is stopped, first run this in PowerShell from the
application directory, adjusting the XAMPP path if necessary:

```powershell
& 'C:\xampp\php\php.exe' .\MQTTListener.php --broker
```

Keep it running while testing. Check the log path displayed on the status page
for startup errors, confirm no other process owns port `8090`, and ensure the
worker can write its state/log directory. CLI PHP needs `stream_socket_server()`
and `stream_socket_client()`; these use PHP streams and do not require the
optional `sockets` extension. Browser auto-start also requires `exec()` and
permission for Apache's service account to launch CLI PHP. If that is prohibited,
run the worker separately instead. `MQTT_PHP_BINARY` in `.env` can
specify the CLI executable; Apache and CLI PHP may use different INI files.

In `C:\xampp\apache\conf\httpd.conf`, uncomment these module lines if disabled.
Do not duplicate existing module or `Listen` directives:

```apache
LoadModule proxy_module modules/mod_proxy.so
LoadModule proxy_http_module modules/mod_proxy_http.so
LoadModule proxy_wstunnel_module modules/mod_proxy_wstunnel.so

Listen 80
Listen 1883
```

Place this reverse proxy in the server configuration, or inside each application
virtual host that should accept MQTT connections, **not** in `.htaccess`:

```apache
ProxyRequests Off
ProxyPass "/mqtt" "ws://127.0.0.1:8090/mqtt"
```

With virtual hosts, ensure the intended application virtual host handles both
ports, for example `<VirtualHost *:80 *:1883>` on an existing application vhost.
`Listen 1883` alone does not select that vhost, document root, or proxy rules.
If port `1883` is already owned by Mosquitto or another service, use Apache's
existing port `80`, or choose an unused port and update both `Listen` and
`MQTT_HA_PORT` plus the client configuration. **Do not add `Listen 8090` to
Apache**: PHP owns that port.

This example proxies `/mqtt`, not the PHP status-page URL. Set
`MQTT_WS_PUBLIC_PATH=/mqtt` in `.env` to align the
displayed public connection URL. Keep the proxy target synchronized with any
overrides of `MQTT_WS_HOST`, `MQTT_WS_PORT`, or `MQTT_WS_PATH`. The shipped
`.htaccess` protects `.env`, `tcp.ip` and token files; it does not contain WebSocket proxy rules.
`mod_rewrite` and `AllowOverride` are not needed for this server-level proxy
(the application's access-protection rules still need their documented overrides).

Validate Apache before restarting it through the XAMPP control panel:

```powershell
& 'C:\xampp\apache\bin\httpd.exe' -t
& 'C:\xampp\apache\bin\httpd.exe' -M
curl.exe --max-time 5 http://127.0.0.1:8090/status
```

The worker's `/status` endpoint should return JSON. Then connect an MQTT
WebSocket client to `ws://<server-IP>:1883/mqtt` (or port `80`); a successful
WebSocket upgrade returns HTTP `101`. A TCP port check alone does not verify
the WebSocket proxy. Check Apache's error log if the worker responds locally
but the proxy fails. Allow inbound TCP only on the chosen Apache ports from
trusted LAN clients, keep `8090` bound to loopback, and do not expose an
anonymous broker to the Internet. HTTPS/WSS on port `443` additionally needs a
configured TLS virtual host, certificate, and `mod_ssl`; it is not required for
the plain local-network WS setup above.

