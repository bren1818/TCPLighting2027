<?php
/*
 *
 * TCP Lighting MQTT Broker
 *
 * A small MQTT 3.1.1 / 5.0 broker (QoS 0/1) that speaks MQTT over WebSockets
 * and is meant to be hosted by the existing Apache/XAMPP web server on port 80:
 *
 *     Browser/client  ->  ws://<host>/MQTTListener.php  ->  Apache proxy
 *                                                              |
 *                                            ws://127.0.0.1:8090/mqtt
 *                                                              |
 *                                            this script (CLI worker)
 *
 * Opening http://<host>/MQTTListener.php in a browser shows the broker status
 * page and starts the broker worker automatically.
 *
 * Incoming MQTT publishes on the command topics below are forwarded to
 * api.php using the four parameters:
 *
 *     fx=toggle|dim
 *     type=room|device
 *     uid=<room or device id>
 *     val=0-100 for brightness (1|0 for toggle)
 *
 * Command topics (prefix is MQTT_TOPIC_PREFIX, default "tcplighting"):
 *
 *     tcplighting/rooms/<roomId>/set           ON | OFF | 0-100 | {"state":"ON","brightness":128}
 *     tcplighting/rooms/<roomId>/toggle        ON | OFF | 1 | 0
 *     tcplighting/rooms/<roomId>/brightness    0-255 (Home Assistant scale) or 0-100
 *     tcplighting/rooms/<roomId>/dim           0-255 or 0-100
 *     tcplighting/devices/<deviceId>/set       same as rooms
 *     tcplighting/devices/<deviceId>/toggle    same as rooms
 *     tcplighting/devices/<deviceId>/brightness
 *     tcplighting/rooms/<roomId>/devices/<deviceId>/set
 *     tcplighting/command                      {"type":"room","uid":"123","fx":"toggle","val":1}
 *
 * Command results are published to tcplighting/result.
 *
 * Home Assistant MQTT discovery:
 *
 *     Every room, device and Light Fixture component device is published as an
 *     MQTT light on the discovery topic
 *     homeassistant/light/tcplighting_<type>_<id>/config (retained).
 *     Names use the formats:
 *       Rooms:                "TCP - Room Name (Room Color)"
 *       Devices:              "TCP - Room Name - Device Name"
 *       Light Fixtures:       "TCP - Fixture - Fixture Name (Device Count)"
 *       Fixture Devices:      "TCP - Fixture Name (Device Count) -> Device Name"
 *     State updates are published retained as JSON {"state":"ON","brightness":50}
 *     to tcplighting/state/rooms/<roomId> and tcplighting/state/devices/<deviceId>.
 *     Broker availability is published retained to tcplighting/status.
 *     Configure with the MQTT_DISCOVERY_* constants below.
 *
 * Command line:
 *
 *     php MQTTListener.php            run the broker in the foreground
 *     php MQTTListener.php --status   print broker status as JSON
 *     php MQTTListener.php --start    start the broker in the background
 *     php MQTTListener.php --stop     stop a background broker
 *
 * All MQTT_* constants below are read from the .env file (or can be
 * overridden by defining them before this script runs). For Apache reverse
 * proxy setup see README.md or the troubleshooting section on the stopped
 * status page.
 *
 */

chdir(__DIR__);
include "include.php";

/* -------------------------------------------------------------------------
 * Configuration defaults
 * ---------------------------------------------------------------------- */

if( ! defined('MQTT_BROKER_NAME') )		define('MQTT_BROKER_NAME', envValue('MQTT_BROKER_NAME', 'TCP Lighting MQTT Broker'));
if( ! defined('MQTT_WS_HOST') )			define('MQTT_WS_HOST', envValue('MQTT_WS_HOST', '127.0.0.1'));	//bind address of the broker worker (localhost only, Apache proxies to it)
if( ! defined('MQTT_WS_PORT') )			define('MQTT_WS_PORT', envValue('MQTT_WS_PORT', 8090));			//keep in sync with the .htaccess proxy rule
if( ! defined('MQTT_WS_PATH') )			define('MQTT_WS_PATH', envValue('MQTT_WS_PATH', '/mqtt'));		//path the worker answers on
if( ! defined('MQTT_WS_PUBLIC_PATH') )	define('MQTT_WS_PUBLIC_PATH', envValue('MQTT_WS_PUBLIC_PATH', '/MQTTListener.php')); //path clients use through Apache
if( ! defined('MQTT_HA_PORT') )			define('MQTT_HA_PORT', envValue('MQTT_HA_PORT', 1883));				//Apache port for MQTT-over-WebSocket, used by Home Assistant (see httpd.conf: Listen 1883)
if( ! defined('MQTT_USERNAME') )		define('MQTT_USERNAME', envValue('MQTT_USERNAME', ''));			//empty = allow anonymous MQTT clients
if( ! defined('MQTT_PASSWORD') )		define('MQTT_PASSWORD', envValue('MQTT_PASSWORD', ''));
if( ! defined('MQTT_TOPIC_PREFIX') )	define('MQTT_TOPIC_PREFIX', envValue('MQTT_TOPIC_PREFIX', 'tcplighting'));
if( ! defined('MQTT_MAX_CLIENTS') )		define('MQTT_MAX_CLIENTS', envValue('MQTT_MAX_CLIENTS', 32));			//Apache needs one worker per open WebSocket connection
if( ! defined('MQTT_MAX_PACKET_SIZE') )	define('MQTT_MAX_PACKET_SIZE', envValue('MQTT_MAX_PACKET_SIZE', 1048576));	//1 MB
if( ! defined('MQTT_PUBLISH_RESULT') )	define('MQTT_PUBLISH_RESULT', envValue('MQTT_PUBLISH_RESULT', 1));
if( ! defined('MQTT_DEBUG') )			define('MQTT_DEBUG', envValue('MQTT_DEBUG', 1));
if( ! defined('MQTT_DISCOVERY_ENABLED') )	define('MQTT_DISCOVERY_ENABLED', envValue('MQTT_DISCOVERY_ENABLED', 1));		//publish Home Assistant MQTT discovery configs
if( ! defined('MQTT_DISCOVERY_PREFIX') )		define('MQTT_DISCOVERY_PREFIX', envValue('MQTT_DISCOVERY_PREFIX', 'homeassistant'));
if( ! defined('MQTT_DISCOVERY_INTERVAL') )	define('MQTT_DISCOVERY_INTERVAL', envValue('MQTT_DISCOVERY_INTERVAL', 60));		//seconds between state refreshes from api.php (0 = startup, birth message and commands only)
if( ! defined('MQTT_HA_STATUS_TOPIC') )	define('MQTT_HA_STATUS_TOPIC', envValue('MQTT_HA_STATUS_TOPIC', 'homeassistant/status')); //Home Assistant birth (online) / will (offline) topic
if( ! defined('MQTT_AUTO_START') )		define('MQTT_AUTO_START', envValue('MQTT_AUTO_START', 1));			//start the worker when the status page is opened

if( ! defined('PHP_PATH') )		define('PHP_PATH', envValue('PHP_PATH', 'C:\\xampp\\php')); //should check if this exists
if( ! defined('MQTT_PHP_BINARY') )		define('MQTT_PHP_BINARY', envValue('MQTT_PHP_BINARY', PHP_PATH.DIRECTORY_SEPARATOR.'php.exe')); //should check if this exists

//Alternate *Mac * use the defined constant PHP_BINDIR assuming its on path
// if( ! defined('MQTT_PHP_BINARY') )		define('MQTT_PHP_BINARY', PHP_BINDIR.DIRECTORY_SEPARATOR.'php'); //should check if this exists

//api.php is called over HTTP. Override this if LOCAL_URL is not correct for the broker.
if( ! defined('MQTT_API_URL') )			define('MQTT_API_URL', envValue('MQTT_API_URL', rtrim(LOCAL_URL, '/').'/api.php'));
if( ! defined('MQTT_HTTP_TIMEOUT') )		define('MQTT_HTTP_TIMEOUT', envValue('MQTT_HTTP_TIMEOUT', 10));
if( ! defined('MQTT_API_VERIFY_TLS') )		define('MQTT_API_VERIFY_TLS', envValue('MQTT_API_VERIFY_TLS', 1));

//Optional runtime path overrides from .env (left undefined when blank).
if( ! defined('MQTT_STATE_DIR') && envValue('MQTT_STATE_DIR', '') !== '' )	define('MQTT_STATE_DIR', envValue('MQTT_STATE_DIR'));
if( ! defined('MQTT_LOG_FILE') && envValue('MQTT_LOG_FILE', '') !== '' )	define('MQTT_LOG_FILE', envValue('MQTT_LOG_FILE'));

/* -------------------------------------------------------------------------
 * Runtime files / logging
 * ---------------------------------------------------------------------- */

function mqttStateDir(){
	static $dir = null;
	if( $dir !== null ){
		return $dir;
	}

	$candidates = array();
	if( defined('MQTT_STATE_DIR') ){
		$candidates[] = MQTT_STATE_DIR;
	}
	//The broker worker usually runs as the Apache user, which may not be able to
	//write into logs/. Prefer a directory both the CLI and Apache can write to.
	//sys_get_temp_dir() differs between CLI and Apache (TMPDIR), so use a fixed
	//shared path on Unix and the SAPI temp directory on Windows.
	if( DIRECTORY_SEPARATOR === '/' ){
		$candidates[] = '/var/tmp/tcplighting-mqtt';
	}
	$candidates[] = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'tcplighting-mqtt';
	$candidates[] = LOG_DIR.DIRECTORY_SEPARATOR.'mqtt';

	foreach( $candidates as $candidate ){
		if( ! is_dir($candidate) ){
			@mkdir($candidate, 0777, true);
		}
		if( is_dir($candidate) && is_writable($candidate) ){
			@chmod($candidate, 0777);
			$dir = $candidate;
			return $dir;
		}
	}

	$dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
	return $dir;
}

function mqttLogFile(){
	if( defined('MQTT_LOG_FILE') ){
		return MQTT_LOG_FILE;
	}
	return mqttStateDir().DIRECTORY_SEPARATOR.'MQTTListener.log';
}

function mqttPidFile(){
	return mqttStateDir().DIRECTORY_SEPARATOR.'MQTTListener.pid';
}

function mqttRetainedFile(){
	return mqttStateDir().DIRECTORY_SEPARATOR.'MQTTListener-retained.json';
}

function mqttLog($message, $debugOnly = false){
	if( $debugOnly && ! MQTT_DEBUG ){
		return;
	}
	$line = date('Y-m-d H:i:s').' '.$message;
	@file_put_contents(mqttLogFile(), $line.PHP_EOL, FILE_APPEND | LOCK_EX);
	@chmod(mqttLogFile(), 0666);

	//Only echo to a real terminal. A background worker's stdout is often
	//redirected to the same log file, which would duplicate every line.
	if( PHP_SAPI === 'cli' && defined('STDOUT') && function_exists('posix_isatty') && @posix_isatty(STDOUT) ){
		@fwrite(STDOUT, $line.PHP_EOL);
	}
}

/* -------------------------------------------------------------------------
 * Command parsing
 * ---------------------------------------------------------------------- */

function mqttNormalizeType($value){
	$type = strtolower(trim((string)$value));
	if( in_array($type, array('room', 'rooms'), true) ){
		return 'room';
	}
	if( in_array($type, array('device', 'devices', 'light', 'lights'), true) ){
		return 'device';
	}
	return false;
}

function mqttParseOnOff($value){
	if( is_bool($value) ){
		return $value ? 1 : 0;
	}
	if( is_int($value) || is_float($value) ){
		if( (float)$value === 0.0 ){ return 0; }
		if( (float)$value === 1.0 ){ return 1; }
		return false;
	}
	if( is_string($value) ){
		$value = strtolower(trim($value));
		if( in_array($value, array('1', 'on', 'true', 'yes', 'open', 'enable', 'enabled'), true) ){
			return 1;
		}
		if( in_array($value, array('0', 'off', 'false', 'no', 'close', 'disable', 'disabled'), true) ){
			return 0;
		}
	}
	return false;
}

function mqttParsePercent($value){
	if( is_bool($value) ){
		return $value ? 100 : 0;
	}
	if( is_numeric($value) ){
		$number = (float)$value;
		if( $number < 0 ){ $number = 0; }
		if( $number > 255 ){ $number = 255; }
		//Home Assistant normally uses 0-255 for brightness; TCP uses 0-100
		if( $number > 100 ){ $number = ($number / 255) * 100; }
		return (int)round($number);
	}
	if( is_string($value) && preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*%?\s*$/', $value, $matches) ){
		return mqttParsePercent((float)$matches[1]);
	}
	return false;
}

function mqttDecodeJson($payload){
	$payload = trim($payload);
	if( $payload === '' || ($payload[0] !== '{' && $payload[0] !== '[') ){
		return null;
	}
	$decoded = json_decode($payload, true);
	if( json_last_error() !== JSON_ERROR_NONE ){
		return false;
	}
	return $decoded;
}

function mqttCommandsFromFx($json){
	$fx = strtolower(trim((string)$json['fx']));
	$value = array_key_exists('val', $json) ? $json['val'] : null;

	if( in_array($fx, array('toggle', 'power'), true) ){
		if( $value === null ){
			$value = array_key_exists('state', $json) ? $json['state'] : 1;
		}
		$onOff = mqttParseOnOff($value);
		if( $onOff === false ){ return false; }
		return array(array('fx' => 'toggle', 'val' => $onOff));
	}

	if( in_array($fx, array('dim', 'brightness', 'level'), true) ){
		if( $value === null ){
			$value = array_key_exists('brightness', $json) ? $json['brightness'] : 100;
		}
		$percent = mqttParsePercent($value);
		if( $percent === false ){ return false; }
		return array(array('fx' => 'dim', 'val' => $percent));
	}

	return false;
}

function mqttCommandsForToggle($payload){
	$json = mqttDecodeJson($payload);
	if( $json === false ){ return false; }

	if( is_array($json) ){
		if( array_key_exists('state', $json) ){
			$value = $json['state'];
		}elseif( array_key_exists('val', $json) ){
			$value = $json['val'];
		}else{
			$value = 1;
		}
	}else{
		$value = trim($payload);
		if( $value === '' ){ $value = 1; }
	}

	$onOff = mqttParseOnOff($value);
	if( $onOff === false ){ return false; }
	return array(array('fx' => 'toggle', 'val' => $onOff));
}

function mqttCommandsForBrightness($payload){
	$json = mqttDecodeJson($payload);
	if( $json === false ){ return false; }

	if( is_array($json) ){
		if( array_key_exists('brightness', $json) ){
			$value = $json['brightness'];
		}elseif( array_key_exists('level', $json) ){
			$value = $json['level'];
		}elseif( array_key_exists('val', $json) ){
			$value = $json['val'];
		}elseif( array_key_exists('state', $json) ){
			$onOff = mqttParseOnOff($json['state']);
			if( $onOff === 0 ){ return array(array('fx' => 'toggle', 'val' => 0)); }
			if( $onOff === 1 ){ return array(array('fx' => 'dim', 'val' => 100)); }
			return false;
		}else{
			return false;
		}
	}else{
		$value = trim($payload);
		if( $value === '' ){ return false; }
		$onOff = mqttParseOnOff($value);
		if( $onOff === 0 ){ return array(array('fx' => 'toggle', 'val' => 0)); }
		if( $onOff === 1 && ! is_numeric($value) ){ return array(array('fx' => 'dim', 'val' => 100)); }
	}

	$percent = mqttParsePercent($value);
	if( $percent === false ){ return false; }
	return array(array('fx' => 'dim', 'val' => $percent));
}

function mqttCommandsForSet($payload){
	$json = mqttDecodeJson($payload);
	if( $json === false ){ return false; }

	if( is_array($json) ){
		if( isset($json['fx']) ){
			return mqttCommandsFromFx($json);
		}

		$onOff = null;
		if( array_key_exists('state', $json) ){
			$onOff = mqttParseOnOff($json['state']);
		}elseif( array_key_exists('power', $json) ){
			$onOff = mqttParseOnOff($json['power']);
		}elseif( array_key_exists('on', $json) ){
			$onOff = mqttParseOnOff($json['on']);
		}

		$brightness = null;
		if( array_key_exists('brightness', $json) ){
			$brightness = mqttParsePercent($json['brightness']);
		}elseif( array_key_exists('level', $json) ){
			$brightness = mqttParsePercent($json['level']);
		}elseif( array_key_exists('val', $json) && $onOff === null ){
			$brightness = mqttParsePercent($json['val']);
		}

		if( $onOff !== null && $onOff !== false ){
			if( $onOff === 0 ){
				return array(array('fx' => 'toggle', 'val' => 0));
			}
			if( $brightness !== null && $brightness !== false ){
				//dim first turns the room/device on in api.php
				return array(array('fx' => 'dim', 'val' => $brightness));
			}
			return array(array('fx' => 'toggle', 'val' => 1));
		}

		if( $brightness !== null && $brightness !== false ){
			return array(array('fx' => 'dim', 'val' => $brightness));
		}

		return false;
	}

	$value = trim($payload);
	if( $value === '' ){ return false; }

	if( preg_match('/^(toggle|power)\s*[:= ]\s*(.+)$/i', $value, $matches) ){
		$onOff = mqttParseOnOff($matches[2]);
		if( $onOff === false ){ return false; }
		return array(array('fx' => 'toggle', 'val' => $onOff));
	}

	if( preg_match('/^(dim|brightness|level)\s*[:= ]\s*(.+)$/i', $value, $matches) ){
		$percent = mqttParsePercent($matches[2]);
		if( $percent === false ){ return false; }
		return array(array('fx' => 'dim', 'val' => $percent));
	}

	$onOff = mqttParseOnOff($value);
	if( $onOff !== false ){
		return array(array('fx' => 'toggle', 'val' => $onOff));
	}

	$percent = mqttParsePercent($value);
	if( $percent !== false ){
		return array(array('fx' => 'dim', 'val' => $percent));
	}

	return false;
}

function mqttCommandsForAction($action, $payload){
	$action = strtolower(trim($action));
	if( $action === 'set' ){
		return mqttCommandsForSet($payload);
	}
	if( in_array($action, array('toggle', 'power'), true) ){
		return mqttCommandsForToggle($payload);
	}
	if( in_array($action, array('brightness', 'dim', 'level'), true) ){
		return mqttCommandsForBrightness($payload);
	}
	return false;
}

/* -------------------------------------------------------------------------
 * api.php call
 * ---------------------------------------------------------------------- */

function mqttCallApi($type, $uid, $fx, $val){
	$params = array(
		'fx' => $fx,
		'type' => $type,
		'uid' => (string)$uid,
		'val' => (string)$val
	);

	$ch = curl_init();
	curl_setopt_array($ch, array(
		CURLOPT_URL => MQTT_API_URL,
		CURLOPT_POST => true,
		CURLOPT_POSTFIELDS => http_build_query($params),
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_CONNECTTIMEOUT => 5,
		CURLOPT_TIMEOUT => MQTT_HTTP_TIMEOUT,
		CURLOPT_USERAGENT => 'TCPLighting-MQTTBroker/2.0',
		CURLOPT_SSL_VERIFYPEER => (bool)MQTT_API_VERIFY_TLS,
		CURLOPT_SSL_VERIFYHOST => MQTT_API_VERIFY_TLS ? 2 : 0
	));

	$raw = curl_exec($ch);
	$curlError = curl_error($ch);
	$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);

	if( $raw === false ){
		return array(
			'ok' => false,
			'httpCode' => $httpCode,
			'response' => null,
			'error' => $curlError,
			'summary' => $curlError
		);
	}

	$decoded = json_decode($raw, true);
	$ok = ($httpCode >= 200 && $httpCode < 300);
	if( is_array($decoded) && isset($decoded['error']) ){
		$ok = false;
	}

	$summary = is_array($decoded) ? json_encode($decoded, JSON_UNESCAPED_SLASHES) : trim($raw);
	if( strlen($summary) > 1000 ){
		$summary = substr($summary, 0, 1000).'...';
	}

	return array(
		'ok' => $ok,
		'httpCode' => $httpCode,
		'response' => is_array($decoded) ? $decoded : $raw,
		'error' => $ok ? null : $summary,
		'summary' => $summary
	);
}

/* -------------------------------------------------------------------------
 * Command execution
 * ---------------------------------------------------------------------- */

function mqttExecuteCommands($client, $baseTopic, $type, $uid, $commands){
	$results = array();
	$allOk = true;

	foreach( $commands as $index => $command ){
		$response = mqttCallApi($type, $uid, $command['fx'], $command['val']);

		if( ! $response['ok'] ){ $allOk = false; }

		$results[] = array(
			'fx' => $command['fx'],
			'val' => $command['val'],
			'ok' => $response['ok'],
			'httpCode' => $response['httpCode'],
			'response' => $response['response'],
			'error' => $response['error']
		);

		mqttLog('API '.($response['ok'] ? 'OK' : 'FAILED').': fx='.$command['fx'].' type='.$type.' uid='.$uid.' val='.$command['val'].' HTTP='.$response['httpCode'].' '.$response['summary']);

		//give the bridge a moment if multiple commands are being sent
		if( $index < sizeof($commands) - 1 ){
			usleep(150000);
		}
	}

	if( MQTT_PUBLISH_RESULT ){
		$resultPayload = array(
			'success' => $allOk,
			'type' => $type,
			'id' => (string)$uid,
			'commands' => $results,
			'timestamp' => date('c')
		);

		try {
			$client->publish($baseTopic.'/result', json_encode($resultPayload, JSON_UNESCAPED_SLASHES));
		} catch( Throwable $e ) {
			mqttLog('Could not publish command result: '.$e->getMessage());
		}
	}

	//Update the Home Assistant state topic immediately. The periodic sync with
	//api.php corrects it if the bridge applied something different.
	if( method_exists($client, 'updateStateAfterCommand') ){
		$client->updateStateAfterCommand($type, $uid, $commands, $allOk);
	}
}

function mqttPublishError($client, $baseTopic, $message){
	mqttLog('ERROR: '.$message);
	if( ! MQTT_PUBLISH_RESULT ){ return; }
	try {
		$client->publish($baseTopic.'/result', json_encode(array(
			'success' => false,
			'error' => $message,
			'timestamp' => date('c')
		), JSON_UNESCAPED_SLASHES));
	} catch( Throwable $e ) {
		mqttLog('Could not publish error result: '.$e->getMessage());
	}
}

function mqttHandleTopic($client, $topic, $payload, $baseTopic){
	$prefix = $baseTopic.'/';
	if( strpos($topic, $prefix) !== 0 ){ return; }

	$tail = substr($topic, strlen($prefix));

	if( $tail === 'command' ){
		mqttHandleGenericCommand($client, $payload, $baseTopic);
		return;
	}

	$segments = explode('/', $tail);
	$action = strtolower(array_pop($segments));
	$type = false;
	$uid = '';

	if( sizeof($segments) === 2 ){
		$type = mqttNormalizeType($segments[0]);
		$uid = $segments[1];
	}elseif( sizeof($segments) === 4 && mqttNormalizeType($segments[0]) === 'room' && strtolower($segments[2]) === 'devices' ){
		//rooms/<roomId>/devices/<deviceId>/<action>
		$type = 'device';
		$uid = $segments[3];
	}else{
		return;
	}

	if( $type === false || $uid === '' ){
		mqttLog('Ignoring command with invalid type or id in topic "'.$topic.'"', true);
		return;
	}

	//ignore state topics or unsupported actions
	if( ! in_array($action, array('set', 'toggle', 'power', 'brightness', 'dim', 'level'), true) ){
		return;
	}

	$commands = mqttCommandsForAction($action, $payload);
	if( $commands === false || sizeof($commands) === 0 ){
		mqttPublishError($client, $baseTopic, 'Invalid payload "'.$payload.'" for topic "'.$topic.'"');
		return;
	}

	mqttExecuteCommands($client, $baseTopic, $type, $uid, $commands);
}

function mqttHandleGenericCommand($client, $payload, $baseTopic){
	$json = mqttDecodeJson($payload);
	if( ! is_array($json) ){
		mqttPublishError($client, $baseTopic, 'Generic command must be a JSON object');
		return;
	}

	$typeValue = isset($json['type']) ? $json['type'] : (isset($json['target']) ? $json['target'] : '');
	$type = mqttNormalizeType($typeValue);

	$uid = isset($json['uid']) ? $json['uid'] : (isset($json['id']) ? $json['id'] : '');
	if( is_array($uid) || is_object($uid) ){ $uid = ''; }

	if( $type === false || (string)$uid === '' ){
		mqttPublishError($client, $baseTopic, 'Generic command requires "type" (room|device) and "uid"');
		return;
	}

	if( isset($json['fx']) ){
		$commands = mqttCommandsFromFx($json);
	}else{
		$commands = mqttCommandsForSet($payload);
	}

	if( $commands === false || sizeof($commands) === 0 ){
		mqttPublishError($client, $baseTopic, 'Generic command requires fx (toggle|dim) and val, or state/brightness');
		return;
	}

	mqttExecuteCommands($client, $baseTopic, $type, (string)$uid, $commands);
}

/* -------------------------------------------------------------------------
 * WebSocket / MQTT helpers
 * ---------------------------------------------------------------------- */

function mqttEncodeLength($length){
	$encoded = '';
	do {
		$byte = $length % 128;
		$length = (int)($length / 128);
		if( $length > 0 ){
			$byte |= 0x80;
		}
		$encoded .= chr($byte);
	} while( $length > 0 );
	return $encoded;
}

function mqttWsFrame($payload, $opcode = 0x2, $fin = true){
	$header = chr(($fin ? 0x80 : 0x00) | ($opcode & 0x0F));
	$length = strlen($payload);
	if( $length < 126 ){
		$header .= chr($length);
	}elseif( $length < 65536 ){
		$header .= chr(126).pack('n', $length);
	}else{
		$header .= chr(127).pack('J', $length);
	}
	return $header.$payload;
}

function mqttWsClosePayload($code, $reason = ''){
	$reason = substr((string)$reason, 0, 120);
	return pack('n', (int)$code).$reason;
}

function mqttTopicMatches($filter, $topic){
	$filterParts = explode('/', $filter);
	$topicParts = explode('/', $topic);

	for( $i = 0; $i < sizeof($filterParts); $i++ ){
		$part = $filterParts[$i];
		if( $part === '#' ){
			return $i === sizeof($filterParts) - 1;
		}
		if( ! isset($topicParts[$i]) ){
			return false;
		}
		if( $part === '+' ){
			continue;
		}
		if( $part !== $topicParts[$i] ){
			return false;
		}
	}

	return sizeof($filterParts) === sizeof($topicParts);
}

function mqttValidTopicName($topic){
	if( ! is_string($topic) || $topic === '' ){ return false; }
	if( strpos($topic, "\0") !== false ){ return false; }
	return strpos($topic, '+') === false && strpos($topic, '#') === false;
}

function mqttValidTopicFilter($filter){
	if( ! is_string($filter) || $filter === '' ){ return false; }
	if( strpos($filter, "\0") !== false ){ return false; }

	$parts = explode('/', $filter);
	foreach( $parts as $index => $part ){
		if( $part === '#' ){
			if( $index !== sizeof($parts) - 1 ){ return false; }
			continue;
		}
		if( strpos($part, '#') !== false ){ return false; }
		if( strpos($part, '+') !== false && $part !== '+' ){ return false; }
	}
	return true;
}

/* -------------------------------------------------------------------------
 * Broker
 * ---------------------------------------------------------------------- */

class TcpLightingMqttBroker {

	private $host;
	private $port;
	private $path;
	private $baseTopic;

	private $server = null;
	private $clients = array();		//id => state
	private $socketIds = array();		//(int)socket => id
	private $nextClientId = 1;
	private $retained = array();		//topic => array('payload' => ..., 'qos' => ...)
	private $startedAt = 0;
	private $running = true;
	private $lastMaintenance = 0;
	private $lastDiscoverySync = 0;

	public function __construct($host, $port, $path, $baseTopic){
		$this->host = $host;
		$this->port = $port;
		$this->path = $path;
		$this->baseTopic = $baseTopic;
		$this->startedAt = time();
		$this->loadRetained();
		$this->installSignals();
	}

	/* ------------------------------------------------------------------ */

	public function run(){
		$errno = 0;
		$errstr = '';
		$context = stream_context_create(array('socket' => array('so_reuseaddr' => true)));

		//A just-stopped worker may still be releasing the port (for example when
		//the status page restarts it), so retry the bind for a few seconds.
		$deadline = microtime(true) + 10;
		$attempt = 0;
		do {
			$attempt++;
			$this->server = @stream_socket_server('tcp://'.$this->host.':'.$this->port, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
			if( $this->server ){ break; }
			mqttLog('Bind attempt '.$attempt.' failed: errno='.$errno.' "'.$errstr.'"', true);
			usleep(250000);
		} while( microtime(true) < $deadline );

		if( ! $this->server ){
			mqttLog('ERROR: could not listen on '.$this->host.':'.$this->port.' ('.$errno.' '.$errstr.')');
			return 1;
		}

		stream_set_blocking($this->server, false);
		$this->writePid();

		mqttLog('MQTT broker listening on ws://'.$this->host.':'.$this->port.$this->path.' (pid '.getmypid().')');
		mqttLog('Command topics: '.$this->baseTopic.'/command, '.$this->baseTopic.'/rooms|devices/<id>/<action>');
		mqttLog('Commands are sent to '.MQTT_API_URL);

		if( MQTT_DISCOVERY_ENABLED ){
			$this->publishRetained($this->statusTopic(), 'online');
			$this->syncDiscovery('startup');
		}

		while( $this->running ){
			$this->tick();
		}

		$this->shutdown();
		mqttLog('MQTT broker stopped.');
		return 0;
	}

	public function stop(){
		$this->running = false;
	}

	public function statusArray(){
		$connected = 0;
		$subscriptions = 0;
		foreach( $this->clients as $client ){
			if( ! empty($client['connected']) ){ $connected++; }
			$subscriptions += sizeof($client['subscriptions']);
		}

		return array(
			'broker' => 'tcplighting',
			'name' => MQTT_BROKER_NAME,
			'version' => '2.0',
			'running' => true,
			'pid' => getmypid(),
			'uptime' => max(0, time() - $this->startedAt),
			'startedAt' => date('c', $this->startedAt),
			'listen' => $this->host.':'.$this->port,
			'path' => $this->path,
			'topicPrefix' => $this->baseTopic,
			'connections' => sizeof($this->clients),
			'mqttClients' => $connected,
			'subscriptions' => $subscriptions,
			'retainedMessages' => sizeof($this->retained),
			'time' => date('c')
		);
	}

	public function publish($topic, $payload, $retain = false){
		$this->broadcast($topic, (string)$payload, 0, (bool)$retain);
	}

	//Publish a retained message and store it for future subscribers.
	private function publishRetained($topic, $payload){
		$payload = (string)$payload;
		$existing = isset($this->retained[$topic]) ? $this->retained[$topic]['payload'] : null;

		if( $payload === '' ){
			if( $existing === null ){ return; }
			unset($this->retained[$topic]);
		}else{
			if( $existing === $payload ){ return; }
			$this->retained[$topic] = array('payload' => $payload, 'qos' => 0);
		}

		$this->saveRetained();
		//Live subscribers see the message with retain=0; new subscribers get
		//retain=1 from the retained store.
		$this->broadcast($topic, $payload, 0, false);
	}

	/* ------------------------------------------------------------------ */
	/* Home Assistant MQTT discovery                                      */
	/* ------------------------------------------------------------------ */

	private function statusTopic(){
		$prefix = trim(MQTT_TOPIC_PREFIX, '/');
		if( $prefix === '' ){ $prefix = 'tcplighting'; }
		return $prefix.'/status';
	}

	private function stateTopic($type, $uid){
		$prefix = trim(MQTT_TOPIC_PREFIX, '/');
		if( $prefix === '' ){ $prefix = 'tcplighting'; }
		return $prefix.'/state/'.($type === 'room' ? 'rooms' : 'devices').'/'.$uid;
	}

	private function deviceAvailabilityTopic($uid){
		$prefix = trim(MQTT_TOPIC_PREFIX, '/');
		if( $prefix === '' ){ $prefix = 'tcplighting'; }
		return $prefix.'/status/devices/'.$uid;
	}

	private function roomAvailabilityTopic($uid){
		$prefix = trim(MQTT_TOPIC_PREFIX, '/');
		if( $prefix === '' ){ $prefix = 'tcplighting'; }
		return $prefix.'/status/rooms/'.$uid;
	}

	private function roomIsOffline($devices){
		if( ! is_array($devices) || sizeof($devices) === 0 ){ return false; }
		$count = 0;
		$offline = 0;
		foreach( $devices as $device ){
			if( ! is_array($device) || ! isset($device['id']) ){ continue; }
			$count++;
			if( isset($device['offline']) && (int)$device['offline'] == 1 ){ $offline++; }
		}
		return $count > 0 && $offline === $count;
	}

	private function discoveryObjectId($value){
		$id = preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$value);
		return $id === '' ? 'unknown' : $id;
	}

	private function deviceDisplayName($roomName, $deviceName){
		$roomName = trim((string)$roomName);
		$deviceName = trim((string)$deviceName);
		return 'TCP - '.($roomName !== '' ? $roomName.' - ' : '').$deviceName;
	}

	private function fixtureDisplayName($fixtureName, $componentCount){
		return 'TCP - Fixture - '.trim((string)$fixtureName).' ('.(int)$componentCount.')';
	}

	private function fixtureComponentDisplayName($fixtureName, $componentCount, $componentName){
		return 'TCP - '.trim((string)$fixtureName).' ('.(int)$componentCount.') -> '.trim((string)$componentName);
	}

	private function roomColorName($colorId){
		$colors = array(
			0 => 'Black',
			1 => 'Green',
			2 => 'Dark Blue',
			3 => 'Red',
			4 => 'Yellow',
			5 => 'Purple',
			6 => 'Orange',
			7 => 'Light Blue',
			8 => 'Pink'
		);
		$key = is_numeric($colorId) ? (int)$colorId : -1;
		return isset($colors[$key]) ? $colors[$key] : '';
	}

	private function roomDisplayName($roomName, $colorId){
		$roomName = trim((string)$roomName);
		$colorName = $this->roomColorName($colorId);
		if( $colorName === '' ){ return 'TCP - '.$roomName; }
		return 'TCP - '.$roomName.' ('.$colorName.')';
	}

	private function statePayload($on, $brightness){
		$brightness = max(0, min(100, (int)round($brightness)));
		if( $on ){
			return json_encode(array('state' => 'ON', 'brightness' => $brightness), JSON_UNESCAPED_SLASHES);
		}
		return json_encode(array('state' => 'OFF'), JSON_UNESCAPED_SLASHES);
	}

	private function discoveryLightConfig($name, $uniqueId, $commandTopic, $stateTopic, $availabilityTopic, $deviceName, $suggestedArea = '', $model = 'Connected by TCP Light', $extraAvailabilityTopic = ''){
		//Each light/room is its own Home Assistant device so it can be assigned
		//to its own area instead of being grouped under one bridge device.
		$device = array(
			'identifiers' => array($uniqueId),
			'name' => $deviceName,
			'manufacturer' => 'TCP',
			'model' => $model
		);
		if( $suggestedArea !== '' ){
			$device['suggested_area'] = $suggestedArea;
		}

		$config = array(
			'name' => $name,
			'unique_id' => $uniqueId,
			'schema' => 'json',
			'command_topic' => $commandTopic,
			'state_topic' => $stateTopic,
			'brightness_scale' => 100,
			'supported_color_modes' => array('brightness'),
			'optimistic' => false,
			'payload_available' => 'online',
			'payload_not_available' => 'offline',
			'device' => $device
		);

		if( $extraAvailabilityTopic !== '' ){
			//Available only when both the broker and the device are online.
			$config['availability'] = array(
				array('topic' => $availabilityTopic),
				array('topic' => $extraAvailabilityTopic)
			);
			$config['availability_mode'] = 'all';
		}else{
			$config['availability_topic'] = $availabilityTopic;
		}

		return json_encode($config, JSON_UNESCAPED_SLASHES);
	}

	private function discoveryTopicsFile(){
		return mqttStateDir().DIRECTORY_SEPARATOR.'MQTTListener-discovery.json';
	}

	private function loadPublishedTopics(){
		$file = $this->discoveryTopicsFile();
		if( ! is_file($file) ){ return array(); }
		$decoded = json_decode((string)@file_get_contents($file), true);
		if( ! is_array($decoded) ){ return array(); }
		$topics = array();
		foreach( $decoded as $topic ){
			if( is_string($topic) && $topic !== '' ){ $topics[] = $topic; }
		}
		return $topics;
	}

	private function savePublishedTopics($topics){
		$file = $this->discoveryTopicsFile();
		@file_put_contents($file, json_encode(array_values($topics), JSON_UNESCAPED_SLASHES), LOCK_EX);
		@chmod($file, 0666);
	}

	//Read the current rooms/devices from api.php and publish discovery configs
	//plus retained state topics for Home Assistant.
	public function syncDiscovery($reason = 'sync'){
		if( ! MQTT_DISCOVERY_ENABLED ){ return; }
		$this->lastDiscoverySync = time();

		//api.php only handles getState when type/uid/val are left empty
		$response = mqttCallApi('', '', 'getState', '');
		if( ! $response['ok'] || ! is_array($response['response']) || ! isset($response['response']['rooms']) || ! is_array($response['response']['rooms']) ){
			mqttLog('Discovery sync ('.$reason.') failed: '.($response['error'] !== null ? $response['error'] : 'unexpected api.php response'));
			return;
		}

		$prefix = trim(MQTT_TOPIC_PREFIX, '/');
		if( $prefix === '' ){ $prefix = 'tcplighting'; }
		$discoveryPrefix = trim(MQTT_DISCOVERY_PREFIX, '/');
		if( $discoveryPrefix === '' ){ $discoveryPrefix = 'homeassistant'; }
		$availabilityTopic = $this->statusTopic();

		$newTopics = array();
		$roomCount = 0;
		$deviceCount = 0;
		$fixtureDeviceCount = 0;
		$offlineCount = 0;
		$offlineRoomCount = 0;
		$publishedDeviceIds = array();

		$this->publishRetained($availabilityTopic, 'online');

		foreach( $response['response']['rooms'] as $room ){
			if( ! is_array($room) || ! isset($room['room_id']) ){ continue; }
			$rid = (string)$room['room_id'];
			if( $rid === '' ){ continue; }

			$roomName = isset($room['name']) && trim((string)$room['name']) !== '' ? trim((string)$room['name']) : 'Room '.$rid;
			$roomFullName = $this->roomDisplayName($roomName, isset($room['colorid']) ? $room['colorid'] : null);
			$roomOn = (isset($room['state']) ? (float)$room['state'] : 0) > 0;
			$roomBrightness = isset($room['brightness']) ? (int)$room['brightness'] : 100;
			$roomDevices = isset($room['devices']) && is_array($room['devices']) ? $room['devices'] : array();
			$roomOffline = $this->roomIsOffline($roomDevices);
			if( $roomOffline ){ $offlineRoomCount++; }
			$roomAvailabilityTopic = $this->roomAvailabilityTopic($rid);

			$configTopic = $discoveryPrefix.'/light/tcplighting_room_'.$this->discoveryObjectId($rid).'/config';
			$stateTopic = $this->stateTopic('room', $rid);
			$this->publishRetained($configTopic, $this->discoveryLightConfig(
				$roomFullName,
				'tcplighting_room_'.$rid,
				$prefix.'/rooms/'.$rid.'/set',
				$stateTopic,
				$availabilityTopic,
				$roomFullName,
				$roomName,
				'Connected by TCP Room',
				$roomAvailabilityTopic
			));
			$this->publishRetained($roomAvailabilityTopic, $roomOffline ? 'offline' : 'online');
			$this->publishRetained($stateTopic, $this->statePayload($roomOn, $roomBrightness));
			$newTopics[] = $configTopic;
			$newTopics[] = $stateTopic;
			$newTopics[] = $roomAvailabilityTopic;
			$roomCount++;

			if( ! $roomDevices ){ continue; }
			foreach( $roomDevices as $device ){
				if( ! is_array($device) || ! isset($device['id']) ){ continue; }
				$did = (string)$device['id'];
				if( $did === '' ){ continue; }

				//Offline devices are still listed in Home Assistant, but their
				//per-device availability topic marks them unavailable.
				$deviceOffline = isset($device['offline']) && (int)$device['offline'] == 1;
				if( $deviceOffline ){ $offlineCount++; }

				$deviceName = isset($device['name']) && trim((string)$device['name']) !== '' ? trim((string)$device['name']) : 'Device '.$did;
				$deviceType = isset($device['prodtype']) ? trim((string)$device['prodtype']) : '';
				$isFixture = ($deviceType === 'Light Fixture');
				$componentCount = isset($device['components']) && is_array($device['components']) ? count($device['components']) : 0;
				$fullName = $isFixture ? $this->fixtureDisplayName($deviceName, $componentCount) : $this->deviceDisplayName($roomName, $deviceName);
				$deviceOn = isset($device['state']) && ((float)$device['state'] > 0);
				$deviceBrightness = isset($device['level']) ? (int)$device['level'] : 100;
				$deviceAvailabilityTopic = $this->deviceAvailabilityTopic($did);

				$configTopic = $discoveryPrefix.'/light/tcplighting_device_'.$this->discoveryObjectId($did).'/config';
				$stateTopic = $this->stateTopic('device', $did);
				$this->publishRetained($configTopic, $this->discoveryLightConfig(
					$fullName,
					'tcplighting_device_'.$did,
					$prefix.'/devices/'.$did.'/set',
					$stateTopic,
					$availabilityTopic,
					$fullName,
					$roomName,
					'Connected by TCP Light',
					$deviceAvailabilityTopic
				));
				$this->publishRetained($deviceAvailabilityTopic, $deviceOffline ? 'offline' : 'online');
				$this->publishRetained($stateTopic, $this->statePayload($deviceOn, $deviceBrightness));
				$newTopics[] = $configTopic;
				$newTopics[] = $stateTopic;
				$newTopics[] = $deviceAvailabilityTopic;
				$publishedDeviceIds[$did] = true;
				$deviceCount++;

				//Fixtures are listed as room devices, but their component bulbs
				//are only returned by DeviceVirtualGetList. Publish each component
				//as its own device light so it can be controlled from Home Assistant.
				if( ! isset($device['components']) || ! is_array($device['components']) ){ continue; }
				foreach( $device['components'] as $component ){
					if( ! is_array($component) || ! isset($component['id']) ){ continue; }
					$componentId = (string)$component['id'];
					if( $componentId === '' || isset($publishedDeviceIds[$componentId]) ){ continue; }

					$componentOffline = isset($component['offline']) && (int)$component['offline'] == 1;
					if( $componentOffline ){ $offlineCount++; }
					$componentName = isset($component['name']) && trim((string)$component['name']) !== '' ? trim((string)$component['name']) : 'Device '.$componentId;
					$componentFullName = $this->fixtureComponentDisplayName($deviceName, $componentCount, $componentName);
					$componentOn = isset($component['state']) && ((float)$component['state'] > 0);
					$componentBrightness = isset($component['level']) ? (int)$component['level'] : 100;
					$componentAvailabilityTopic = $this->deviceAvailabilityTopic($componentId);

					$componentConfigTopic = $discoveryPrefix.'/light/tcplighting_device_'.$this->discoveryObjectId($componentId).'/config';
					$componentStateTopic = $this->stateTopic('device', $componentId);
					$this->publishRetained($componentConfigTopic, $this->discoveryLightConfig(
						$componentFullName,
						'tcplighting_device_'.$componentId,
						$prefix.'/devices/'.$componentId.'/set',
						$componentStateTopic,
						$availabilityTopic,
						$componentFullName,
						$roomName,
						'Connected by TCP Light',
						$componentAvailabilityTopic
					));
					$this->publishRetained($componentAvailabilityTopic, $componentOffline ? 'offline' : 'online');
					$this->publishRetained($componentStateTopic, $this->statePayload($componentOn, $componentBrightness));
					$newTopics[] = $componentConfigTopic;
					$newTopics[] = $componentStateTopic;
					$newTopics[] = $componentAvailabilityTopic;
					$publishedDeviceIds[$componentId] = true;
					$deviceCount++;
					$fixtureDeviceCount++;
				}
			}
		}

		//Clear retained discovery/state topics for rooms or devices that no longer exist
		$removed = 0;
		foreach( $this->loadPublishedTopics() as $oldTopic ){
			if( ! in_array($oldTopic, $newTopics, true) ){
				$this->publishRetained($oldTopic, '');
				$removed++;
			}
		}
		$this->savePublishedTopics($newTopics);

		$offlineParts = array();
		if( $offlineCount > 0 ){ $offlineParts[] = $offlineCount.' offline devices'; }
		if( $offlineRoomCount > 0 ){ $offlineParts[] = $offlineRoomCount.' offline rooms'; }
		$offlineSummary = $offlineParts ? ' ('.implode(', ', $offlineParts).')' : '';
		mqttLog('Discovery sync ('.$reason.'): '.$roomCount.' room lights, '.$deviceCount.' device lights'.($fixtureDeviceCount > 0 ? ' (including '.$fixtureDeviceCount.' fixture devices)' : '').$offlineSummary.($removed > 0 ? ', removed '.$removed.' stale topics' : ''));
	}

	//Apply a successful command to the retained state topic so Home Assistant
	//sees the new state immediately; the next sync with api.php corrects it.
	public function updateStateAfterCommand($type, $uid, $commands, $allOk){
		if( ! MQTT_DISCOVERY_ENABLED || ! $allOk ){ return; }
		$type = mqttNormalizeType($type);
		if( $type === false ){ return; }
		$uid = (string)$uid;
		if( $uid === '' ){ return; }

		$stateTopic = $this->stateTopic($type, $uid);
		//Do not create a state topic for a room/device that is not published
		//(for example an offline device skipped by discovery).
		if( ! isset($this->retained[$stateTopic]) ){ return; }

		$currentOn = false;
		$currentBrightness = 100;
		$decoded = json_decode($this->retained[$stateTopic]['payload'], true);
		if( is_array($decoded) ){
			$currentOn = isset($decoded['state']) && strtoupper((string)$decoded['state']) === 'ON';
			if( isset($decoded['brightness']) ){ $currentBrightness = (int)$decoded['brightness']; }
		}

		foreach( $commands as $command ){
			$fx = strtolower((string)$command['fx']);
			$val = (float)$command['val'];
			if( $fx === 'toggle' ){
				$currentOn = $val > 0;
				if( $currentOn && $currentBrightness <= 0 ){ $currentBrightness = 100; }
			}elseif( $fx === 'dim' ){
				$currentBrightness = max(0, min(100, (int)round($val)));
				$currentOn = $currentBrightness > 0;
			}
		}

		$this->publishRetained($stateTopic, $this->statePayload($currentOn, $currentBrightness));
	}

	/* ------------------------------------------------------------------ */

	private function installSignals(){
		if( ! function_exists('pcntl_signal') || ! function_exists('pcntl_async_signals') ){
			return;
		}
		pcntl_async_signals(true);
		$handler = function($signal){
			mqttLog('Received signal '.$signal.', shutting down...');
			$this->running = false;
		};
		@pcntl_signal(SIGTERM, $handler);
		@pcntl_signal(SIGINT, $handler);
		@pcntl_signal(SIGHUP, $handler);
	}

	private function writePid(){
		@file_put_contents(mqttPidFile(), (string)getmypid(), LOCK_EX);
		@chmod(mqttPidFile(), 0666);
	}

	private function removePid(){
		$file = mqttPidFile();
		if( ! is_file($file) ){ return; }
		$pid = trim((string)@file_get_contents($file));
		if( $pid === (string)getmypid() ){
			@unlink($file);
		}
	}

	private function shutdown(){
		if( MQTT_DISCOVERY_ENABLED ){
			$this->publishRetained($this->statusTopic(), 'offline');
		}

		//Do not spend time sending close frames here: stopping must release the
		//listening port immediately so a restart can bind without waiting.
		foreach( array_keys($this->clients) as $id ){
			if( ! isset($this->clients[$id]) ){ continue; }
			$socket = $this->clients[$id]['socket'];
			@fclose($socket);
			unset($this->socketIds[(int)$socket]);
			unset($this->clients[$id]);
		}
		if( $this->server !== null ){
			@fclose($this->server);
			$this->server = null;
		}
		$this->saveRetained();
		$this->removePid();
	}

	/* ------------------------------------------------------------------ */

	private function tick(){
		$read = array($this->server);
		$write = array();
		$except = null;

		foreach( $this->clients as $id => $client ){
			if( ! empty($client['socket']) ){
				$read[] = $client['socket'];
				if( $client['out'] !== '' ){
					$write[] = $client['socket'];
				}
			}
		}

		$ready = @stream_select($read, $write, $except, 1);
		if( $ready === false ){
			return; //interrupted by a signal
		}

		if( $ready > 0 ){
			foreach( $read as $socket ){
				if( $socket === $this->server ){
					$this->acceptClients();
					continue;
				}
				$id = isset($this->socketIds[(int)$socket]) ? $this->socketIds[(int)$socket] : null;
				if( $id === null || ! isset($this->clients[$id]) ){
					continue;
				}
				$this->readClient($id);
			}

			foreach( $write as $socket ){
				$id = isset($this->socketIds[(int)$socket]) ? $this->socketIds[(int)$socket] : null;
				if( $id !== null && isset($this->clients[$id]) ){
					$this->flushClient($id);
					if( isset($this->clients[$id]) && $this->clients[$id]['closing'] && $this->clients[$id]['out'] === '' ){
						$this->closeClient($id, 1000, 'closed');
					}
				}
			}
		}

		if( time() - $this->lastMaintenance >= 2 ){
			$this->lastMaintenance = time();
			$this->maintenance();
		}

		if( MQTT_DISCOVERY_ENABLED && MQTT_DISCOVERY_INTERVAL > 0 && time() - $this->lastDiscoverySync >= MQTT_DISCOVERY_INTERVAL ){
			$this->syncDiscovery('periodic refresh');
		}
	}

	private function acceptClients(){
		while( ($socket = @stream_socket_accept($this->server, 0)) !== false ){
			if( sizeof($this->clients) >= MQTT_MAX_CLIENTS ){
				@fclose($socket);
				continue;
			}

			stream_set_blocking($socket, false);
			$id = $this->nextClientId++;

			$this->clients[$id] = array(
				'socket' => $socket,
				'address' => @stream_socket_get_name($socket, true),
				'ws' => false,
				'protocol' => 0,		//3 = MQTT 3.1, 4 = MQTT 3.1.1, 5 = MQTT 5.0
				'handshakeDeadline' => time() + 10,
				'in' => '',
				'out' => '',
				'mqtt' => '',
				'connected' => false,
				'clientId' => '',
				'keepAlive' => 0,
				'lastActivity' => time(),
				'subscriptions' => array(),
				'nextPacketId' => 1,
				'will' => null,
				'graceful' => false,
				'closing' => false
			);
			$this->socketIds[(int)$socket] = $id;

			mqttLog('New connection from '.$this->clients[$id]['address'], true);
		}
	}

	private function readClient($id){
		$socket = $this->clients[$id]['socket'];
		$data = @fread($socket, 65536);

		if( $data === false || ($data === '' && feof($socket)) ){
			$this->closeClient($id, 1006, 'connection closed by peer');
			return;
		}

		if( $data === '' ){
			return;
		}

		$this->clients[$id]['in'] .= $data;
		$this->clients[$id]['lastActivity'] = time();

		if( ! $this->clients[$id]['ws'] ){
			$this->processHandshake($id);
		}

		if( isset($this->clients[$id]) && $this->clients[$id]['ws'] ){
			$this->processWebSocketFrames($id);
		}
	}

	private function processHandshake($id){
		$buffer = $this->clients[$id]['in'];
		$end = strpos($buffer, "\r\n\r\n");

		if( $end === false ){
			if( strlen($buffer) > 16384 ){
				$this->httpError($id, 431, 'Request Header Fields Too Large');
			}elseif( time() > $this->clients[$id]['handshakeDeadline'] ){
				$this->httpError($id, 408, 'Request Timeout');
			}
			return;
		}

		$header = substr($buffer, 0, $end);
		$rest = substr($buffer, $end + 4);
		$lines = explode("\r\n", $header);
		$requestLine = trim(array_shift($lines));

		$headers = array();
		foreach( $lines as $line ){
			$parts = explode(':', $line, 2);
			if( sizeof($parts) !== 2 ){ continue; }
			$headers[strtolower(trim($parts[0]))] = trim($parts[1]);
		}

		$requestParts = preg_split('/\s+/', $requestLine);
		$method = isset($requestParts[0]) ? strtoupper($requestParts[0]) : '';
		$target = isset($requestParts[1]) ? $requestParts[1] : '/';

		$upgrade = isset($headers['upgrade']) ? strtolower($headers['upgrade']) : '';
		$connection = isset($headers['connection']) ? strtolower($headers['connection']) : '';
		$key = isset($headers['sec-websocket-key']) ? $headers['sec-websocket-key'] : '';
		$version = isset($headers['sec-websocket-version']) ? $headers['sec-websocket-version'] : '';

		if( $upgrade !== 'websocket' || strpos($connection, 'upgrade') === false ){
			$this->httpStatus($id, $target);
			return;
		}

		if( $method !== 'GET' || $key === '' || $version !== '13' ){
			$this->httpError($id, 400, 'Bad Request');
			return;
		}

		$accept = base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
		$response = "HTTP/1.1 101 Switching Protocols\r\n"
			."Upgrade: websocket\r\n"
			."Connection: Upgrade\r\n"
			."Sec-WebSocket-Accept: ".$accept."\r\n";

		if( isset($headers['sec-websocket-protocol']) ){
			$offered = array_map('trim', explode(',', strtolower($headers['sec-websocket-protocol'])));
			foreach( $offered as $protocol ){
				if( $protocol === 'mqtt' || $protocol === 'mqttv3.1' ){
					$response .= 'Sec-WebSocket-Protocol: '.$protocol."\r\n";
					break;
				}
			}
		}
		$response .= "\r\n";

		$this->clients[$id]['ws'] = true;
		$this->clients[$id]['in'] = $rest;
		$this->rawWrite($this->clients[$id]['socket'], $response);

		mqttLog('WebSocket connected: '.$this->clients[$id]['address'].' '.$target, true);
	}

	private function httpError($id, $code, $text){
		$body = $code.' '.$text."\n";
		$response = 'HTTP/1.1 '.$code.' '.$text."\r\n"
			."Content-Type: text/plain; charset=utf-8\r\n"
			."Content-Length: ".strlen($body)."\r\n"
			."Connection: close\r\n"
			."Cache-Control: no-store\r\n\r\n".$body;
		$this->rawWrite($this->clients[$id]['socket'], $response);
		$this->closeClient($id, 0, $text);
	}

	private function httpStatus($id, $target = '/'){
		$path = parse_url($target, PHP_URL_PATH);
		$stopping = in_array(strtolower((string)$path), array('/stop', '/shutdown'), true);

		if( $stopping ){
			$body = json_encode(array('stopping' => true, 'pid' => getmypid()), JSON_UNESCAPED_SLASHES)."\n";
		}else{
			$body = json_encode($this->statusArray(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
		}
		$response = "HTTP/1.1 200 OK\r\n"
			."Content-Type: application/json; charset=utf-8\r\n"
			."Content-Length: ".strlen($body)."\r\n"
			."Connection: close\r\n"
			."Cache-Control: no-store\r\n"
			."Access-Control-Allow-Origin: *\r\n\r\n".$body;
		$this->rawWrite($this->clients[$id]['socket'], $response);

		if( $stopping ){
			mqttLog('Stop requested over the local control port.');
			$this->running = false;
		}

		$this->closeClient($id, 0, $stopping ? 'stop served' : 'status served');
	}

	private function processWebSocketFrames($id){
		while( isset($this->clients[$id]) ){
			$buffer = $this->clients[$id]['in'];
			if( strlen($buffer) < 2 ){ return; }

			$b0 = ord($buffer[0]);
			$b1 = ord($buffer[1]);
			$fin = ($b0 & 0x80) !== 0;
			$opcode = $b0 & 0x0F;
			$masked = ($b1 & 0x80) !== 0;
			$length = $b1 & 0x7F;
			$offset = 2;

			if( $length === 126 ){
				if( strlen($buffer) < 4 ){ return; }
				$length = unpack('n', substr($buffer, 2, 2))[1];
				$offset = 4;
			}elseif( $length === 127 ){
				if( strlen($buffer) < 10 ){ return; }
				$length = unpack('J', substr($buffer, 2, 8))[1];
				$offset = 10;
			}

			if( $length > MQTT_MAX_PACKET_SIZE ){
				$this->closeClient($id, 1009, 'message too big');
				return;
			}

			$maskLength = $masked ? 4 : 0;
			if( strlen($buffer) < $offset + $maskLength + $length ){ return; }

			$mask = $masked ? substr($buffer, $offset, 4) : '';
			$payload = substr($buffer, $offset + $maskLength, $length);
			$consumed = $offset + $maskLength + $length;
			$this->clients[$id]['in'] = substr($buffer, $consumed);
			$this->clients[$id]['lastActivity'] = time();

			if( $masked ){
				for( $i = 0; $i < $length; $i++ ){
					$payload[$i] = $payload[$i] ^ $mask[$i % 4];
				}
			}

			if( $opcode === 0x8 ){ //close
				$this->closeClient($id, 1000, 'closed by client');
				return;
			}

			if( $opcode === 0x9 ){ //ping
				$this->queue($id, mqttWsFrame($payload, 0xA));
				continue;
			}

			if( $opcode === 0xA ){ //pong
				continue;
			}

			if( $opcode !== 0x0 && $opcode !== 0x1 && $opcode !== 0x2 ){
				$this->closeClient($id, 1002, 'unsupported opcode');
				return;
			}

			if( $opcode === 0x1 ){
				$this->closeClient($id, 1003, 'MQTT payload must be binary');
				return;
			}

			//Continuation and binary frames are all part of the MQTT byte stream.
			$this->clients[$id]['mqtt'] .= $payload;
			$this->processMqttBuffer($id);
		}
	}

	private function processMqttBuffer($id){
		while( isset($this->clients[$id]) ){
			$buffer = $this->clients[$id]['mqtt'];
			if( strlen($buffer) < 2 ){ return; }

			$type = ord($buffer[0]) >> 4;
			$flags = ord($buffer[0]) & 0x0F;
			$offset = 1;
			$remaining = 0;
			$multiplier = 1;
			$complete = false;

			for( $i = 0; $i < 4; $i++ ){
				if( ! isset($buffer[$offset]) ){ return; }
				$encoded = ord($buffer[$offset]);
				$offset++;
				$remaining += ($encoded & 0x7F) * $multiplier;
				if( ($encoded & 0x80) === 0 ){
					$complete = true;
					break;
				}
				$multiplier *= 128;
			}

			if( ! $complete || $remaining > MQTT_MAX_PACKET_SIZE ){
				$this->closeClient($id, 1009, 'invalid packet length');
				return;
			}

			if( strlen($buffer) < $offset + $remaining ){ return; }

			$body = substr($buffer, $offset, $remaining);
			$this->clients[$id]['mqtt'] = substr($buffer, $offset + $remaining);

			$this->handleMqttPacket($id, $type, $flags, $body);
		}
	}

	private function handleMqttPacket($id, $type, $flags, $body){
		if( ! isset($this->clients[$id]) ){ return; }
		$this->clients[$id]['lastActivity'] = time();

		if( ! $this->clients[$id]['connected'] && $type !== 1 ){
			$this->closeClient($id, 1008, 'CONNECT required first');
			return;
		}

		switch( $type ){
			case 1: //CONNECT
				$this->handleConnect($id, $body);
				break;
			case 3: //PUBLISH
				$this->handlePublish($id, $flags, $body);
				break;
			case 4: //PUBACK (we deliver at QoS 0, so just consume it)
				break;
			case 6: //PUBREL (QoS 2 is rejected in handlePublish)
				break;
			case 7: //PUBCOMP
				break;
			case 8: //SUBSCRIBE
				$this->handleSubscribe($id, $body);
				break;
			case 10: //UNSUBSCRIBE
				$this->handleUnsubscribe($id, $body);
				break;
			case 12: //PINGREQ
				$this->sendMqttPacket($id, chr(0xD0).chr(0));
				break;
			case 14: //DISCONNECT
				$this->clients[$id]['graceful'] = true;
				$this->closeClient($id, 1000, 'client disconnected');
				break;
			default:
				$this->closeClient($id, 1008, 'unsupported MQTT packet type '.$type);
				break;
		}
	}

	private function handleConnect($id, $body){
		if( $this->clients[$id]['connected'] ){
			$this->closeClient($id, 1008, 'duplicate CONNECT');
			return;
		}

		$offset = 0;
		$protocolName = $this->readString($body, $offset);
		$protocolLevel = $this->readByte($body, $offset);

		if( $protocolName === false || $protocolLevel === false ){
			$this->closeClient($id, 1008, 'malformed CONNECT');
			return;
		}

		$this->clients[$id]['protocol'] = ($protocolLevel === 5) ? 5 : 0;

		if( ! (($protocolName === 'MQTT' && ($protocolLevel === 4 || $protocolLevel === 5)) || ($protocolName === 'MQIsdp' && $protocolLevel === 3)) ){
			$this->connack($id, 1);
			$this->closeClient($id, 1000, 'unsupported protocol version '.$protocolLevel);
			return;
		}
		$this->clients[$id]['protocol'] = $protocolLevel;

		$connectFlags = $this->readByte($body, $offset);
		if( $connectFlags === false || ($connectFlags & 0x01) !== 0 ){
			$this->closeClient($id, 1008, 'invalid CONNECT flags');
			return;
		}

		$keepAlive = $this->readUInt16($body, $offset);
		if( $keepAlive === false || ! $this->skipPropertiesIfV5($id, $body, $offset) ){
			$this->closeClient($id, 1008, 'malformed CONNECT');
			return;
		}
		$clientId = $this->readString($body, $offset);

		if( $clientId === false ){
			$this->closeClient($id, 1008, 'malformed CONNECT');
			return;
		}

		$willFlag = ($connectFlags & 0x04) !== 0;
		$willQos = ($connectFlags >> 3) & 0x03;
		$willRetain = ($connectFlags & 0x20) !== 0;
		$passwordFlag = ($connectFlags & 0x40) !== 0;
		$usernameFlag = ($connectFlags & 0x80) !== 0;

		$will = null;
		if( $willFlag ){
			//MQTT 5 carries Will Properties before the Will Topic
			if( ! $this->skipPropertiesIfV5($id, $body, $offset) ){
				$this->closeClient($id, 1008, 'malformed will properties');
				return;
			}
			$willTopic = $this->readString($body, $offset);
			$willMessage = $this->readString($body, $offset);
			if( $willTopic === false || $willMessage === false || $willQos > 1 ){
				$this->closeClient($id, 1008, 'malformed will');
				return;
			}
			$will = array(
				'topic' => $willTopic,
				'payload' => $willMessage,
				'qos' => $willQos,
				'retain' => $willRetain
			);
		}

		$username = '';
		$password = '';
		if( $usernameFlag ){
			$username = $this->readString($body, $offset);
			if( $username === false ){ $username = ''; }
		}
		if( $passwordFlag ){
			$password = $this->readString($body, $offset);
			if( $password === false ){ $password = ''; }
		}

		if( MQTT_USERNAME !== '' ){
			$userOk = ((string)$username === MQTT_USERNAME);
			$passOk = ((string)$password === MQTT_PASSWORD);
			if( ! $userOk || ! $passOk ){
				mqttLog('Rejected MQTT client '.$this->clients[$id]['address'].' (bad username or password)');
				$this->connack($id, 4);
				$this->markClosing($id, 1000, 'not authorized');
				return;
			}
		}

		$clientId = trim((string)$clientId);
		if( $clientId === '' ){
			$clientId = 'auto-'.substr(bin2hex(random_bytes(4)), 0, 8);
		}

		//A second connection with the same id takes over (MQTT 3.1.1 3.1.4)
		foreach( array_keys($this->clients) as $otherId ){
			if( $otherId === $id ){ continue; }
			$other = $this->clients[$otherId];
			if( ! empty($other['connected']) && $other['clientId'] === $clientId ){
				mqttLog('Client id "'.$clientId.'" reconnected; closing old connection', true);
				$this->closeClient($otherId, 1000, 'session taken over');
			}
		}

		$this->clients[$id]['clientId'] = $clientId;
		$this->clients[$id]['keepAlive'] = (int)$keepAlive;
		$this->clients[$id]['connected'] = true;
		$this->clients[$id]['subscriptions'] = array();
		$this->clients[$id]['will'] = $will;
		$this->clients[$id]['graceful'] = false;
		$this->clients[$id]['lastActivity'] = time();

		$this->connack($id, 0);
		mqttLog('MQTT client "'.$clientId.'" connected from '.$this->clients[$id]['address'].' (MQTT '.$protocolLevel.', keepalive '.$keepAlive.'s)');
	}

	private function handlePublish($id, $flags, $body){
		$qos = ($flags >> 1) & 0x03;
		$retain = ($flags & 0x01) === 0x01;

		if( $qos === 3 ){
			$this->closeClient($id, 1008, 'invalid QoS');
			return;
		}
		if( $qos === 2 ){
			$this->closeClient($id, 1008, 'QoS 2 is not supported');
			return;
		}

		$offset = 0;
		$topic = $this->readString($body, $offset);
		if( $topic === false || ! mqttValidTopicName($topic) ){
			$this->closeClient($id, 1008, 'invalid publish topic');
			return;
		}

		$packetId = null;
		if( $qos === 1 ){
			$packetId = $this->readUInt16($body, $offset);
			if( $packetId === false ){
				$this->closeClient($id, 1008, 'missing packet id');
				return;
			}
		}

		if( ! $this->skipPropertiesIfV5($id, $body, $offset) ){
			$this->closeClient($id, 1008, 'malformed PUBLISH properties');
			return;
		}

		$payload = (string)substr($body, $offset);

		if( $qos === 1 ){
			$this->sendPuback($id, $packetId);
		}

		if( $retain ){
			if( $payload === '' ){
				unset($this->retained[$topic]);
			}else{
				$this->retained[$topic] = array('payload' => $payload, 'qos' => $qos);
			}
			$this->saveRetained();
		}

		$safePayload = str_replace(array("\r", "\n"), array('\r', '\n'), $payload);
		if( strlen($safePayload) > 500 ){ $safePayload = substr($safePayload, 0, 500).'...'; }
		mqttLog('MQTT publish "'.$topic.'" from "'.$this->clients[$id]['clientId'].'" payload "'.$safePayload.'"', true);

		$this->broadcast($topic, $payload, $qos, false);

		//A retained command is a stored state, not a new command to execute.
		if( ! $retain ){
			mqttHandleTopic($this, $topic, $payload, $this->baseTopic);
		}

		//Home Assistant publishes its birth message (online) on this topic after
		//connecting and its last will (offline) when it stops. Refresh discovery
		//and states when Home Assistant comes online.
		if( MQTT_DISCOVERY_ENABLED && $topic === MQTT_HA_STATUS_TOPIC && strtolower(trim($payload)) === 'online' ){
			$this->syncDiscovery('Home Assistant birth message');
		}
	}

	private function handleSubscribe($id, $body){
		$offset = 0;
		$packetId = $this->readUInt16($body, $offset);
		if( $packetId === false ){
			$this->closeClient($id, 1008, 'malformed SUBSCRIBE');
			return;
		}

		if( ! $this->skipPropertiesIfV5($id, $body, $offset) ){
			$this->closeClient($id, 1008, 'malformed SUBSCRIBE properties');
			return;
		}

		$isV5 = $this->clients[$id]['protocol'] === 5;
		$codes = '';
		$granted = array();

		while( $offset < strlen($body) ){
			$filter = $this->readString($body, $offset);
			$requestedOptions = $this->readByte($body, $offset);
			if( $filter === false || $requestedOptions === false ){
				$this->closeClient($id, 1008, 'malformed SUBSCRIBE');
				return;
			}

			if( ! mqttValidTopicFilter($filter) ){
				$codes .= chr($isV5 ? 0x8F : 0x80);
				continue;
			}

			//Bits 0-1 are the requested QoS; the other bits are MQTT 5 options
			$qos = min((int)($requestedOptions & 0x03), 1);
			$this->clients[$id]['subscriptions'][$filter] = $qos;
			$granted[$filter] = $qos;
			$codes .= chr($qos);
		}

		//MQTT 5 SUBACK has a properties length byte after the packet id
		$subackBody = pack('n', $packetId).($isV5 ? chr(0) : '').$codes;
		$this->sendMqttPacket($id, chr(0x90).mqttEncodeLength(strlen($subackBody)).$subackBody);

		foreach( $granted as $filter => $qos ){
			foreach( $this->retained as $topic => $message ){
				if( mqttTopicMatches($filter, $topic) ){
					$this->deliver($id, $topic, $message['payload'], min($qos, $message['qos']), true);
				}
			}
		}

		mqttLog('Client "'.$this->clients[$id]['clientId'].'" subscribed to '.implode(', ', array_keys($granted)), true);
	}

	private function handleUnsubscribe($id, $body){
		$offset = 0;
		$packetId = $this->readUInt16($body, $offset);
		if( $packetId === false ){
			$this->closeClient($id, 1008, 'malformed UNSUBSCRIBE');
			return;
		}

		if( ! $this->skipPropertiesIfV5($id, $body, $offset) ){
			$this->closeClient($id, 1008, 'malformed UNSUBSCRIBE properties');
			return;
		}

		$unsubscribed = 0;
		while( $offset < strlen($body) ){
			$filter = $this->readString($body, $offset);
			if( $filter === false ){ break; }
			unset($this->clients[$id]['subscriptions'][$filter]);
			$unsubscribed++;
		}

		if( $this->clients[$id]['protocol'] === 5 ){
			//MQTT 5 UNSUBACK: packet id, properties length, one reason code per filter
			$codes = str_repeat(chr(0x00), max(1, $unsubscribed));
			$unsubackBody = pack('n', $packetId).chr(0).$codes;
		}else{
			$unsubackBody = pack('n', $packetId);
		}
		$this->sendMqttPacket($id, chr(0xB0).mqttEncodeLength(strlen($unsubackBody)).$unsubackBody);
	}

	private function connack($id, $code){
		$protocol = isset($this->clients[$id]) ? $this->clients[$id]['protocol'] : 0;
		if( $protocol === 5 ){
			//MQTT 5: acknowledge flags, reason code, properties length (0)
			$reason = 0x00;
			if( $code === 1 ){ $reason = 0x84; }		//Unsupported protocol version
			elseif( $code === 4 ){ $reason = 0x86; }	//Bad user name or password
			elseif( $code !== 0 ){ $reason = 0x80; }	//Unspecified error
			$this->sendMqttPacket($id, chr(0x20).chr(3).chr(0).chr($reason).chr(0));
			return;
		}
		$this->sendMqttPacket($id, chr(0x20).chr(2).chr(0).chr((int)$code));
	}

	private function sendPuback($id, $packetId){
		if( $this->clients[$id]['protocol'] === 5 ){
			//Packet id, reason code 0x00 (success), properties length 0
			$this->sendMqttPacket($id, chr(0x40).chr(4).pack('n', $packetId).chr(0).chr(0));
		}else{
			$this->sendMqttPacket($id, chr(0x40).chr(2).pack('n', $packetId));
		}
	}

	/* ------------------------------------------------------------------ */

	private function broadcast($topic, $payload, $qos = 0, $retain = false){
		foreach( array_keys($this->clients) as $id ){
			if( ! isset($this->clients[$id]) || empty($this->clients[$id]['connected']) ){
				continue;
			}

			$granted = $this->subscriptionQos($id, $topic);
			if( $granted === null ){
				continue;
			}

			$this->deliver($id, $topic, $payload, min($qos, $granted), $retain);
		}
	}

	private function subscriptionQos($id, $topic){
		if( empty($this->clients[$id]['subscriptions']) ){
			return null;
		}
		$granted = null;
		foreach( $this->clients[$id]['subscriptions'] as $filter => $qos ){
			if( mqttTopicMatches($filter, $topic) ){
				$granted = $granted === null ? $qos : max($granted, $qos);
			}
		}
		return $granted;
	}

	private function deliver($id, $topic, $payload, $qos, $retain){
		if( ! isset($this->clients[$id]) ){ return; }

		$qos = min((int)$qos, 1);
		$body = pack('n', strlen($topic)).$topic;

		if( $qos > 0 ){
			$packetId = $this->nextPacketId($id);
			$body .= pack('n', $packetId);
		}

		if( $this->clients[$id]['protocol'] === 5 ){
			$body .= chr(0); //property length 0
		}

		$body .= $payload;
		$header = 0x30 | ($qos << 1) | ($retain ? 0x01 : 0x00);
		$this->queue($id, mqttWsFrame(chr($header).mqttEncodeLength(strlen($body)).$body, 0x2));
	}

	private function nextPacketId($id){
		if( ! isset($this->clients[$id]) ){ return 1; }
		$packetId = $this->clients[$id]['nextPacketId'];
		$this->clients[$id]['nextPacketId']++;
		if( $this->clients[$id]['nextPacketId'] > 65535 ){
			$this->clients[$id]['nextPacketId'] = 1;
		}
		if( $packetId < 1 ){ $packetId = 1; }
		return $packetId;
	}

	private function sendMqttPacket($id, $packet){
		$this->queue($id, mqttWsFrame($packet, 0x2));
	}

	private function queue($id, $data){
		if( ! isset($this->clients[$id]) ){ return; }
		$this->clients[$id]['out'] .= $data;
		if( strlen($this->clients[$id]['out']) > 2097152 ){
			$this->closeClient($id, 1009, 'client is too slow');
			return;
		}
		$this->flushClient($id);
	}

	private function flushClient($id){
		if( ! isset($this->clients[$id]) ){ return; }
		$socket = $this->clients[$id]['socket'];
		$out = $this->clients[$id]['out'];

		if( $out === '' ){ return; }

		$written = @fwrite($socket, $out);
		if( $written === false ){
			$this->closeClient($id, 1006, 'write failed');
			return;
		}
		if( $written > 0 ){
			$this->clients[$id]['out'] = substr($out, $written);
		}
	}

	private function closeClient($id, $code = 1000, $reason = ''){
		if( ! isset($this->clients[$id]) ){ return; }
		$client = $this->clients[$id];

		if( $client['ws'] ){
			if( $code !== 0 && $code !== 1005 && $code !== 1006 ){
				//Do not flush here: a failing write would re-enter closeClient().
				$this->rawWrite($client['socket'], mqttWsFrame(mqttWsClosePayload($code, $reason), 0x8));
			}
		}

		$will = null;
		if( ! empty($client['connected']) ){
			mqttLog('MQTT client "'.$client['clientId'].'" disconnected ('.$code.' '.$reason.')');

			//Publish the last will unless the client sent DISCONNECT first.
			if( empty($client['graceful']) && ! empty($client['will']) ){
				$will = $client['will'];
			}
		}

		@fclose($client['socket']);
		unset($this->socketIds[(int)$client['socket']]);
		unset($this->clients[$id]);

		if( $will !== null ){
			if( $will['retain'] ){
				if( $will['payload'] === '' ){
					unset($this->retained[$will['topic']]);
				}else{
					$this->retained[$will['topic']] = array('payload' => $will['payload'], 'qos' => $will['qos']);
				}
				$this->saveRetained();
			}
			mqttLog('Publishing last will on "'.$will['topic'].'"', true);
			$this->broadcast($will['topic'], $will['payload'], $will['qos'], false);
		}
	}

	private function markClosing($id, $code, $reason){
		if( ! isset($this->clients[$id]) ){ return; }
		$this->flushClient($id);
		if( $this->clients[$id]['out'] === '' ){
			$this->closeClient($id, $code, $reason);
			return;
		}
		$this->clients[$id]['closing'] = true;
	}

	private function rawWrite($socket, $data){
		@stream_set_blocking($socket, true);
		@stream_set_timeout($socket, 2);
		@fwrite($socket, $data);
		@stream_set_blocking($socket, false);
	}

	/* ------------------------------------------------------------------ */

	private function maintenance(){
		$now = time();
		foreach( array_keys($this->clients) as $id ){
			if( ! isset($this->clients[$id]) ){ continue; }
			$client = $this->clients[$id];

			if( ! $client['ws'] && $now > $client['handshakeDeadline'] + 5 ){
				$this->closeClient($id, 0, 'handshake timeout');
				continue;
			}

			if( $client['connected'] && $client['keepAlive'] > 0 ){
				$limit = (int)ceil($client['keepAlive'] * 1.5);
				if( $now - $client['lastActivity'] > $limit ){
					$this->closeClient($id, 1000, 'keepalive timeout');
				}
			}
		}
	}

	/* ------------------------------------------------------------------ */

	private function readByte($data, &$offset){
		if( ! isset($data[$offset]) ){ return false; }
		$value = ord($data[$offset]);
		$offset++;
		return $value;
	}

	private function readUInt16($data, &$offset){
		if( strlen($data) < $offset + 2 ){ return false; }
		$value = unpack('n', substr($data, $offset, 2))[1];
		$offset += 2;
		return $value;
	}

	private function readString($data, &$offset){
		$length = $this->readUInt16($data, $offset);
		if( $length === false || strlen($data) < $offset + $length ){ return false; }
		$value = substr($data, $offset, $length);
		$offset += $length;
		return $value;
	}

	private function readVarInt($data, &$offset){
		$value = 0;
		$multiplier = 1;
		for( $i = 0; $i < 4; $i++ ){
			if( ! isset($data[$offset]) ){ return false; }
			$encoded = ord($data[$offset]);
			$offset++;
			$value += ($encoded & 0x7F) * $multiplier;
			if( ($encoded & 0x80) === 0 ){ return $value; }
			$multiplier *= 128;
		}
		return false;
	}

	//Skip an MQTT 5 property block: variable byte length followed by that many bytes.
	private function skipProperties($data, &$offset){
		$length = $this->readVarInt($data, $offset);
		if( $length === false || strlen($data) < $offset + $length ){ return false; }
		$offset += $length;
		return true;
	}

	//Only MQTT 5 packets carry a properties block; MQTT 3.x packets do not.
	private function skipPropertiesIfV5($id, $data, &$offset){
		if( ! isset($this->clients[$id]) || $this->clients[$id]['protocol'] !== 5 ){ return true; }
		return $this->skipProperties($data, $offset);
	}

	/* ------------------------------------------------------------------ */

	private function loadRetained(){
		$file = mqttRetainedFile();
		if( ! is_file($file) ){ return; }

		$raw = @file_get_contents($file);
		if( $raw === false || $raw === '' ){ return; }

		$decoded = json_decode($raw, true);
		if( ! is_array($decoded) ){ return; }

		foreach( $decoded as $topic => $entry ){
			if( ! is_array($entry) || ! isset($entry['payload']) ){ continue; }
			$payload = base64_decode($entry['payload'], true);
			if( $payload === false ){ continue; }
			$qos = isset($entry['qos']) ? min((int)$entry['qos'], 1) : 0;
			$this->retained[(string)$topic] = array('payload' => $payload, 'qos' => $qos);
		}
	}

	private function saveRetained(){
		$stored = array();
		foreach( $this->retained as $topic => $entry ){
			$stored[$topic] = array(
				'payload' => base64_encode($entry['payload']),
				'qos' => (int)$entry['qos']
			);
		}
		@file_put_contents(mqttRetainedFile(), json_encode($stored, JSON_UNESCAPED_SLASHES), LOCK_EX);
		@chmod(mqttRetainedFile(), 0666);
	}
}

/* -------------------------------------------------------------------------
 * Broker process control (status page + CLI)
 * ---------------------------------------------------------------------- */

function mqttBrokerPid(){
	$file = mqttPidFile();
	if( ! is_file($file) ){ return 0; }
	$pid = (int)trim((string)@file_get_contents($file));
	if( $pid <= 0 ){ return 0; }
	return $pid;
}

function mqttBrokerHttpRequest($path, $timeoutMs = 600){
	$timeout = max(0.05, $timeoutMs / 1000);
	$errno = 0;
	$errstr = '';
	$socket = @stream_socket_client('tcp://'.MQTT_WS_HOST.':'.MQTT_WS_PORT, $errno, $errstr, $timeout);
	if( ! $socket ){
		return null;
	}

	stream_set_timeout($socket, 1);
	@fwrite($socket, "GET ".$path." HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
	$raw = @stream_get_contents($socket);
	@fclose($socket);

	if( $raw === false || $raw === '' ){ return null; }

	$split = strpos($raw, "\r\n\r\n");
	if( $split === false ){ return null; }

	return array(
		'header' => substr($raw, 0, $split),
		'body' => substr($raw, $split + 4)
	);
}

function mqttBrokerStatus($timeoutMs = 400){
	$response = mqttBrokerHttpRequest('/status', $timeoutMs);
	if( $response === null ){ return null; }

	$status = json_decode($response['body'], true);
	if( ! is_array($status) ){ return null; }
	$status['pidFile'] = mqttBrokerPid();
	return $status;
}

function mqttBrokerIsRunning($timeoutMs = 400){
	return mqttBrokerStatus($timeoutMs) !== null;
}

function mqttBrokerSpawn($waitMs = 2500){
	if( mqttBrokerIsRunning(250) ){
		return array('started' => false, 'message' => 'Broker is already running.');
	}

	if( ! function_exists('exec') ){
		return array('started' => false, 'message' => 'exec() is disabled; start the broker manually: php MQTTListener.php');
	}

	$php = MQTT_PHP_BINARY;
	if( ! is_file($php) || ! is_executable($php) ){
		$php = PHP_BINDIR.DIRECTORY_SEPARATOR.(DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php');
	}
	if( ! is_file($php) || ! is_executable($php) ){
		$message = 'Cannot start broker: no executable CLI PHP found at '.MQTT_PHP_BINARY.' or '.$php.'. Set MQTT_PHP_BINARY in config.inc.php to an existing CLI PHP executable.';
		mqttLog($message);
		return array('started' => false, 'message' => $message);
	}

	$lock = @fopen(mqttStateDir().DIRECTORY_SEPARATOR.'MQTTListener.lock', 'c');
	if( $lock ){
		@chmod(mqttStateDir().DIRECTORY_SEPARATOR.'MQTTListener.lock', 0666);
		@flock($lock, LOCK_EX);
	}

	$log = mqttLogFile();
	$spawnedPid = 0;

	if( DIRECTORY_SEPARATOR === '\\' ){
		$command = 'start /B "" '.escapeshellarg($php).' '.escapeshellarg(__FILE__).' --broker >> '.escapeshellarg($log).' 2>&1';
		@exec($command);
	}else{
		//No nohup here: Apache workers have no controlling terminal and nohup fails
		//with "can't detach from console". The redirections are enough to detach.
		$command = escapeshellarg($php).' '.escapeshellarg(__FILE__).' --broker >> '.escapeshellarg($log).' 2>&1 < /dev/null & echo $!';
		$output = array();
		@exec($command, $output);
		$spawnedPid = isset($output[0]) ? (int)trim($output[0]) : 0;
	}

	mqttLog('Requested broker start (pid '.$spawnedPid.').');

	if( $lock ){
		@flock($lock, LOCK_UN);
		@fclose($lock);
	}

	$deadline = microtime(true) + ($waitMs / 1000);
	while( microtime(true) < $deadline ){
		usleep(150000);
		if( mqttBrokerIsRunning(200) ){
			return array('started' => true, 'message' => 'Broker started.');
		}
	}

	return array('started' => false, 'message' => 'The broker did not answer yet. Check '.mqttLogFile().'.');
}

function mqttBrokerStop($timeoutMs = 4000){
	$pid = mqttBrokerPid();

	//Ask the worker to stop through its local control port. This also works
	//when the CLI and the worker run as different users.
	$response = mqttBrokerHttpRequest('/stop', 1200);
	if( $response !== null ){
		$deadline = microtime(true) + ($timeoutMs / 1000);
		while( microtime(true) < $deadline ){
			usleep(150000);
			if( mqttBrokerStatus(200) === null ){
				@unlink(mqttPidFile());
				return array('stopped' => true, 'message' => 'Broker stopped.');
			}
		}
	}

	if( $pid <= 0 ){
		return array('stopped' => false, 'message' => 'No broker pid file found.');
	}

	$signalled = false;
	if( function_exists('posix_kill') ){
		$signalled = @posix_kill($pid, 15); //SIGTERM (pcntl is not loaded under Apache)
	}elseif( DIRECTORY_SEPARATOR === '\\' ){
		@exec('taskkill /PID '.(int)$pid.' /T /F');
		$signalled = true;
	}else{
		@exec('kill '.escapeshellarg((string)$pid));
		$signalled = true;
	}

	if( ! $signalled ){
		return array('stopped' => false, 'message' => 'Could not signal broker process '.$pid.'.');
	}

	$deadline = microtime(true) + ($timeoutMs / 1000);
	while( microtime(true) < $deadline ){
		usleep(150000);
		if( function_exists('posix_kill') ){
			if( ! @posix_kill($pid, 0) ){ break; }
		}else{
			if( ! mqttBrokerIsRunning(200) ){ break; }
		}
	}

	if( function_exists('posix_kill') && @posix_kill($pid, 0) ){
		@posix_kill($pid, 9); //SIGKILL
	}

	@unlink(mqttPidFile());
	return array('stopped' => true, 'message' => 'Broker stopped.');
}

/* -------------------------------------------------------------------------
 * CLI entry point
 * ---------------------------------------------------------------------- */

function mqttCliMain($argv){
	$command = isset($argv[1]) ? strtolower(trim($argv[1])) : '--broker';
	$baseTopic = trim(MQTT_TOPIC_PREFIX, '/');
	if( $baseTopic === '' ){ $baseTopic = 'tcplighting'; }

	switch( $command ){
		case '--broker':
		case 'broker':
		case 'run':
		case 'start-fg':
			$broker = new TcpLightingMqttBroker(MQTT_WS_HOST, MQTT_WS_PORT, MQTT_WS_PATH, $baseTopic);
			exit($broker->run());

		case '--start':
		case 'start':
			$result = mqttBrokerSpawn();
			echo $result['message'].PHP_EOL;
			exit($result['started'] ? 0 : 1);

		case '--stop':
		case 'stop':
			$result = mqttBrokerStop();
			echo $result['message'].PHP_EOL;
			exit($result['stopped'] ? 0 : 1);

		case '--status':
		case 'status':
			$status = mqttBrokerStatus(800);
			if( $status === null ){
				echo json_encode(array('running' => false, 'pid' => mqttBrokerPid())).PHP_EOL;
				exit(1);
			}
			echo json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
			exit(0);

		case '--help':
		case '-h':
		case 'help':
		default:
			echo "TCP Lighting MQTT broker\n\n";
			echo "Usage: php MQTTListener.php [--broker|--start|--stop|--status]\n";
			echo "  --broker  run the broker in the foreground (default)\n";
			echo "  --start   start the broker in the background\n";
			echo "  --stop    stop the background broker\n";
			echo "  --status  print broker status as JSON\n";
			exit(0);
	}
}

/* -------------------------------------------------------------------------
 * Web entry point (Apache)
 * ---------------------------------------------------------------------- */

function mqttWebMain(){
	header('Cache-Control: no-store');
	header('X-Content-Type-Options: nosniff');
	header('Referrer-Policy: no-referrer');

	$action = isset($_GET['action']) ? strtolower(trim($_GET['action'])) : '';
	$wantsJson = (isset($_GET['format']) && strtolower($_GET['format']) === 'json') || (isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

	$notices = array();

	if( $action === 'start' || $action === 'restart' ){
		if( $action === 'restart' ){
			$result = mqttBrokerStop();
			$notices[] = $result['message'];
		}
		$result = mqttBrokerSpawn();
		$notices[] = $result['message'];
	}elseif( $action === 'stop' ){
		$result = mqttBrokerStop();
		$notices[] = $result['message'];
	}

	$status = mqttBrokerStatus(500);

	if( $status === null && MQTT_AUTO_START && ! $wantsJson && $action === '' && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'GET' ){
		$result = mqttBrokerSpawn(3000);
		$notices[] = $result['message'];
		$status = mqttBrokerStatus(1000);
	}

	if( $wantsJson ){
		header('Content-Type: application/json; charset=utf-8');
		header('Access-Control-Allow-Origin: *');
		if( $status === null ){
			http_response_code(503);
			echo json_encode(array(
				'running' => false,
				'listing' => isset($notices) ? $notices : array(),
				'pid' => mqttBrokerPid(),
				'connect' => mqttPublicConnectUrl(),
				'time' => date('c')
			), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
			exit;
		}
		$status['connect'] = mqttPublicConnectUrl();
		echo json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
		exit;
	}

	mqttRenderStatusPage($status, $notices);
}

function mqttPublicHost(){
	$host = '';
	if( isset($_SERVER['HTTP_HOST']) ){
		$host = $_SERVER['HTTP_HOST'];
	}elseif( isset($_SERVER['SERVER_NAME']) ){
		$host = $_SERVER['SERVER_NAME'];
	}
	$host = preg_replace('/[^A-Za-z0-9\.\-\[\]:]/', '', (string)$host);
	if( $host === '' ){ $host = 'localhost'; }
	return $host;
}

function mqttPublicScheme(){
	$https = (! empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off');
	if( ! $https && isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443 ){
		$https = true;
	}
	if( ! $https && isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https' ){
		$https = true;
	}
	return $https ? 'wss' : 'ws';
}

function mqttPublicConnectUrl(){
	return mqttPublicScheme().'://'.mqttPublicHost().MQTT_WS_PUBLIC_PATH;
}

function mqttRenderStatusPage($status, $notices){
	$running = $status !== null;
	$host = mqttPublicHost();
	$base = mqttPublicScheme().'://'.$host.MQTT_WS_PUBLIC_PATH;
	$direct = 'ws://'.MQTT_WS_HOST.':'.MQTT_WS_PORT.MQTT_WS_PATH;
	$prefix = trim(MQTT_TOPIC_PREFIX, '/');
	if( $prefix === '' ){ $prefix = 'tcplighting'; }

	$e = function($value){ return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); };

	if( $running ){
		http_response_code(200);
	}else{
		http_response_code(503);
	}

	header('Content-Type: text/html; charset=utf-8');
	echo '<!DOCTYPE html>'."\n";
	echo '<html lang="en"><head><meta charset="utf-8">'."\n";
	echo '<meta name="viewport" content="width=device-width, initial-scale=1">'."\n";
	echo '<title>'.htmlspecialchars(MQTT_BROKER_NAME, ENT_QUOTES, 'UTF-8').'</title>'."\n";
	echo '<link rel="stylesheet" href="css/style.css"></head><body class="MQTTListener"><main>'."\n";

	echo '<h1>'.htmlspecialchars(MQTT_BROKER_NAME, ENT_QUOTES, 'UTF-8').' '
		.'<span class="pill '.($running ? 'on' : 'off').'">'.($running ? 'running' : 'stopped').'</span></h1>'."\n";
	echo '<p class="muted">MQTT 5.0 / 3.1.1 over WebSockets, hosted by Apache. Commands are bridged to <code>api.php</code>.</p>'."\n";

	foreach( $notices as $notice ){
		echo '<p class="note">'.$e($notice).'</p>'."\n";
	}

	echo '<h2>Connect</h2>'."\n";
	echo '<table>';
	echo '<tr><th>Through Apache (port 80)</th><td><code>'.$e($base).'</code></td></tr>';
	echo '<tr><th>Home Assistant</th><td><code>ws://'.$e($host).':'.MQTT_HA_PORT.'/mqtt</code> &mdash; transport <strong>WebSockets</strong>, path <code>/mqtt</code>, protocol <strong>5</strong> (3.1.1 also accepted)</td></tr>';
	echo '<tr><th>Home Assistant discovery</th><td>'.(MQTT_DISCOVERY_ENABLED ? 'enabled, prefix <code>'.$e(MQTT_DISCOVERY_PREFIX).'</code>, refresh every '.$e(MQTT_DISCOVERY_INTERVAL).'s' : 'disabled').'</td></tr>';
	echo '<tr><th>Direct to broker worker</th><td><code>'.$e($direct).'</code></td></tr>';
	echo '<tr><th>MQTT username</th><td>'.(MQTT_USERNAME === '' ? '<span class="muted">anonymous</span>' : '<code>'.$e(MQTT_USERNAME).'</code>').'</td></tr>';
	echo '<tr><th>Topic prefix</th><td><code>'.$e($prefix).'</code></td></tr>';
	echo '</table>'."\n";

	echo '<p class="note">Clients must use MQTT over WebSockets (binary frames, subprotocol <code>mqtt</code>). '
		.'Apache needs <code>mod_proxy</code>, <code>mod_proxy_http</code>, <code>mod_proxy_wstunnel</code> and a WebSocket reverse-proxy rule; see the README for configuration. '
		.'Raw MQTT over TCP is not served here, so configure Home Assistant with the <strong>WebSockets</strong> transport (enable Advanced Mode to see it). '
		.'Home Assistant 2026.6 and newer require MQTT protocol version 5; this broker supports both 5.0 and 3.1.1.</p>'."\n";

	echo '<h2>Status</h2>'."\n";
	echo '<table>';
	if( $running ){
		echo '<tr><th>Process id</th><td>'.$e($status['pid']).'</td></tr>';
		echo '<tr><th>Uptime</th><td>'.$e(mqttFormatDuration($status['uptime'])).'</td></tr>';
		echo '<tr><th>Listening on</th><td><code>'.$e($status['listen'].$status['path']).'</code></td></tr>';
		echo '<tr><th>MQTT clients</th><td>'.$e($status['mqttClients']).' of '.$e(MQTT_MAX_CLIENTS).' max ('.$e($status['connections']).' WebSocket connections)</td></tr>';
		echo '<tr><th>Subscriptions</th><td>'.$e($status['subscriptions']).'</td></tr>';
		echo '<tr><th>Retained messages</th><td>'.$e($status['retainedMessages']).'</td></tr>';
		echo '<tr><th>Started at</th><td>'.$e($status['startedAt']).'</td></tr>';
	}else{
		$pid = mqttBrokerPid();
		echo '<tr><th>Process id</th><td>'.($pid > 0 ? $e($pid) : 'not running').'</td></tr>';
		echo '<tr><th>Listening on</th><td><code>'.MQTT_WS_HOST.':'.MQTT_WS_PORT.MQTT_WS_PATH.'</code> (not reachable)</td></tr>';
		echo '<tr><th>Log file</th><td><code>'.$e(mqttLogFile()).'</code></td></tr>';
	}
	echo '</table>'."\n";

	

	if( ! $running ){
		echo '<h2>Listener troubleshooting (Apache / XAMPP)</h2>'."\n";
		echo '<p>The status check could not reach the PHP worker at <code>'.$e($direct).'</code>. '
			.'Apache settings alone cannot start that worker. First run the following in a terminal from the application directory '
			.'(use <code>C:\xampp\php\php.exe</code> on XAMPP) and check the log shown above:</p>';
		echo '<pre>'.$e('php MQTTListener.php --broker').'</pre>';
		echo '<p>Keep this foreground process running while testing. Check that CLI PHP provides <code>stream_socket_server()</code> '
			.'and <code>stream_socket_client()</code>, that port <code>'.$e(MQTT_WS_PORT).'</code> is free, and that the worker can write its state/log directory. '
			.'For browser auto-start, Apache must be allowed to execute CLI PHP via <code>exec()</code>; otherwise start the worker separately. '
			.'Set <code>MQTT_PHP_BINARY</code> in <code>config.inc.php</code> to the CLI executable if needed.</p>';
		echo '<p>Once the worker answers, configure Apache separately. In XAMPP edit <code>C:\xampp\apache\conf\httpd.conf</code> '
			.'or an included virtual-host configuration. Enable these modules (uncomment existing lines; do not load them twice):</p>';
		$config = "LoadModule proxy_module modules/mod_proxy.so\n"
			."LoadModule proxy_http_module modules/mod_proxy_http.so\n"
			."LoadModule proxy_wstunnel_module modules/mod_proxy_wstunnel.so\n\n"
			."# Keep the existing web listener; add only missing Listen directives.\n"
			."Listen 80\n";
		if( (int)MQTT_HA_PORT !== 80 ){
			$config .= 'Listen '.(int)MQTT_HA_PORT."\n";
		}
		$config .= "\n# Place these in the server/vhost serving the MQTT requests, not .htaccess.\n"
			."ProxyRequests Off\n"
			.'ProxyPass "/mqtt" "'.$direct.'"'."\n";
		echo '<pre>'.$e($config).'</pre>';
		echo '<p>This example proxies <code>/mqtt</code>, leaving <code>MQTTListener.php</code> as the PHP status page. '
			.'Set <code>MQTT_WS_PUBLIC_PATH</code> to <code>/mqtt</code> in <code>config.inc.php</code> so the displayed public connection URL matches this rule. '
			.'Keep the proxy target in sync with <code>MQTT_WS_HOST</code>, <code>MQTT_WS_PORT</code> and <code>MQTT_WS_PATH</code>.</p>';
		echo '<p>If you use virtual hosts, ensure the intended application virtual host handles both port <code>80</code> and port <code>'.$e(MQTT_HA_PORT).'</code>; '
			.'<code>Listen</code> alone does not select the correct document root or proxy rules. '
			.'The shipped <code>.htaccess</code> protects token files but does not configure this proxy. '
			.'No rewrite module is required for the <code>/mqtt</code> ProxyPass rule. Do not add Apache <code>Listen '.$e(MQTT_WS_PORT).'</code>: that port belongs to PHP.</p>';
		echo '<p>Run <code>C:\xampp\apache\bin\httpd.exe -t</code> to check syntax and <code>httpd.exe -M</code> to verify modules, '
			.'then restart Apache through the XAMPP control panel. If Apache fails to bind, check for another service (such as Mosquitto) using port <code>'.$e(MQTT_HA_PORT).'</code>. '
			.'Allow inbound TCP on the chosen Apache port only from trusted LAN clients; keep the worker on loopback. '
			.'Test the worker locally at <code>http://'.$e(MQTT_WS_HOST).':'.$e(MQTT_WS_PORT).'/status</code>, '
			.'then test a WebSocket connection to <code>ws://&lt;server-IP&gt;:'.$e(MQTT_HA_PORT).'/mqtt</code>. '
			.'A successful upgrade returns HTTP <code>101</code>. This is WebSocket MQTT, not raw TCP MQTT.</p>';
	}

	echo '<h2>Actions</h2><p class="actions">';
	echo '<a href="?">Refresh</a>';
	if( $running ){
		echo '<a href="?action=restart">Restart broker</a>';
		echo '<a href="?action=stop">Stop broker</a>';
	}else{
		echo '<a href="?action=start">Start broker</a>';
	}
	echo '<a href="?format=json">JSON status</a>';
	echo '</p>'."\n";

	echo '<h2>Command topics</h2>'."\n";
	echo '<table>
		<tr><th><code>'.$e($prefix).'/rooms/&lt;roomId&gt;/set</code></th><td>ON | OFF | 0-100 | {"state":"ON","brightness":128}</td></tr>
		<tr><th><code>'.$e($prefix).'/rooms/&lt;roomId&gt;/toggle</code></th><td>ON | OFF | 1 | 0</td></tr>
		<tr><th><code>'.$e($prefix).'/rooms/&lt;roomId&gt;/brightness</code></th><td>0-255 (Home Assistant scale) or 0-100</td></tr>
		<tr><th><code>'.$e($prefix).'/rooms/&lt;roomId&gt;/dim</code></th><td>0-255 or 0-100</td></tr>
		<tr><th><code>'.$e($prefix).'/devices/&lt;deviceId&gt;/set</code></th><td>Same as a room</td></tr>
		<tr><th><code>'.$e($prefix).'/devices/&lt;deviceId&gt;/toggle</code></th><td>Same as a room</td></tr>
		<tr><th><code>'.$e($prefix).'/rooms/&lt;roomId&gt;/devices/&lt;deviceId&gt;/set</code></th><td>Same as a room</td></tr>
		<tr><th><code>'.$e($prefix).'/command</code></th><td>{"type":"room","uid":"123","fx":"toggle","val":1}</td></tr>
		<tr><th><code>'.$e($prefix).'/result</code></th><td>Command results are published here</td></tr>
	</table>'."\n";

	echo '<h2>Home Assistant</h2>'."\n";
	echo '<p class="note">Home Assistant connects over the <strong>WebSockets</strong> transport on Apache port <code>'.MQTT_HA_PORT.'</code>. '
		.'In the MQTT integration enter broker <code>'.$e($host).'</code>, port <code>'.MQTT_HA_PORT.'</code>, transport <strong>WebSockets</strong>, WebSocket path <code>/mqtt</code> and protocol <strong>5</strong>. '
		.'Enable <em>Advanced Mode</em> in your Home Assistant profile to expose the transport, path and protocol fields. '
		.'Rooms and devices are announced with MQTT Discovery (<code>'.$e(MQTT_DISCOVERY_PREFIX).'/light/.../config</code>) and should appear automatically under Settings &rarr; Devices &amp; services &rarr; MQTT. '
		.'Web browsers, Node/Python WebSocket MQTT clients and <code>mqtt.js</code> can also connect with <code>ws://</code>.</p>'."\n";

	echo '</main></body></html>';
}

function mqttFormatDuration($seconds){
	$seconds = max(0, (int)$seconds);
	$days = (int)floor($seconds / 86400);
	$hours = (int)floor(($seconds % 86400) / 3600);
	$minutes = (int)floor(($seconds % 3600) / 60);
	$secs = $seconds % 60;

	if( $days > 0 ){ return $days.'d '.$hours.'h '.$minutes.'m'; }
	if( $hours > 0 ){ return $hours.'h '.$minutes.'m '.$secs.'s'; }
	if( $minutes > 0 ){ return $minutes.'m '.$secs.'s'; }
	return $secs.'s';
}

/* -------------------------------------------------------------------------
 * Main
 * ---------------------------------------------------------------------- */

if( PHP_SAPI === 'cli' ){
	mqttCliMain(isset($_SERVER['argv']) ? $_SERVER['argv'] : array());
}else{
	mqttWebMain();
}
