<?php
/*TCP Lighting Configuration Options
  All configuration values (except LOG_DIR) are read from the .env file in this directory.*/

if( ! function_exists('loadLightingEnv') ){
	function loadLightingEnv($file){
		$values = array();
		if( ! is_readable($file) ){
			return $values;
		}
		$lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		if( ! is_array($lines) ){
			return $values;
		}

		foreach( $lines as $line ){
			$line = trim($line);
			if( $line === '' || $line[0] === '#' ){
				continue;
			}
			if( stripos($line, 'export ') === 0 ){
				$line = trim(substr($line, 7));
			}
			$pos = strpos($line, '=');
			if( $pos === false ){
				continue;
			}

			$key = trim(substr($line, 0, $pos));
			$value = trim(substr($line, $pos + 1));
			if( $key === '' ){
				continue;
			}

			if( strlen($value) >= 2 && (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'")) ){
				$quote = $value[0];
				$value = substr($value, 1, -1);
				if( $quote === '"' ){
					$value = str_replace(array('\\n', '\\r', '\\"', '\\\\'), array("\n", "\r", '"', '\\'), $value);
				}
			}else{
				//Strip inline comments that are preceded by whitespace.
				$value = preg_replace('/\s+#.*$/', '', $value);
			}

			$values[$key] = $value;
		}

		return $values;
	}
}

if( ! function_exists('envValue') ){
	function envValue($key, $default = null){
		static $values = null;
		if( $values === null ){
			$values = loadLightingEnv(dirname(__FILE__) . DIRECTORY_SEPARATOR . '.env');
		}
		if( array_key_exists($key, $values) ){
			return $values[$key];
		}
		return $default;
	}
}

define("LIGTHING_BRIDGE_IP", 				envValue("LIGTHING_BRIDGE_IP", "")); 			        // IP address of TCP Bridge/Gateway - set a fixed IP (e.g. "192.168.1.TCP") or "auto"/empty to find it automatically
define("LIGHTING_BRIDGE_PORT", 				envValue("LIGHTING_BRIDGE_PORT", "443"));			// 443 for new firmware, 80 for legacy - If you don't know, leave it at 443
define("BRIDGE_DISCOVERY_TIMEOUT_MS", 		envValue("BRIDGE_DISCOVERY_TIMEOUT_MS", 400));		// Per-host timeout in milliseconds when scanning the local network for open bridge ports
define("BRIDGE_DISCOVERY_CACHE_TTL", 		envValue("BRIDGE_DISCOVERY_CACHE_TTL", 300));		// Seconds to trust the cached bridge IP before re-checking it
$bridgeCacheFile = envValue("BRIDGE_DISCOVERY_CACHE_FILE", "tcp.ip");
if( $bridgeCacheFile !== '' && ! preg_match('#^(?:[A-Za-z]:[\\\\/]|[\\\\/])#', $bridgeCacheFile) ){
	$bridgeCacheFile = dirname(__FILE__) . DIRECTORY_SEPARATOR . $bridgeCacheFile;
}
define("BRIDGE_DISCOVERY_CACHE_FILE", 		$bridgeCacheFile); 								// Stores the last found bridge IP
define("LOCAL_URL", 						envValue("LOCAL_URL", "http://localhost"));			// Address of your webserver running this - this is used in runSchedule to call the API

define("USER_EMAIL",    					envValue("USER_EMAIL", "you@email.com")); 			// I think this is so you dont have to regenerate tokens if you run this script elsewhere
define("USER_PASSWORD", 					envValue("USER_PASSWORD", "can-be-anything"));		// can be anything
define("USE_TOKEN_FILE", 					envValue("USE_TOKEN_FILE", 1)); 					// store the token in a file vs hard coding it below otherwise fill in TOKEN in .env

define("FORCE_FADE_ON", 					envValue("FORCE_FADE_ON", 0));						//makes it so when lights are turned off they fade to 0 (Like Philips Bulbs)
define("FORCE_FADE_OFF", 					envValue("FORCE_FADE_OFF", 0));						//makes it so when lights are turned on they fade to their assigned value from 0 (Like Philips Bulbs)

define("SAVE_SCHEDULE", 					envValue("SAVE_SCHEDULE", 1)); 						//saves schedule to a binary file on save schedule.sched
define("LOG_ACTIONS", 						envValue("LOG_ACTIONS", 1)); 						//saves completed actions to schedule.actioned
define("LOG_API_CALLS", 					envValue("LOG_API_CALLS", 1));						//log issued API calls

//should add PHP_PORT, MQTT_BROKER_IP, MQTT_BROKER_PORT for MQTT integration if needed

/*
	IFTTT Integration - https://github.com/bren1818/TCPLightingWebInterface/wiki/IFTTT-Integration
	These settings  should be used in conjunction with your firewall and the .htaccess file.
*/

define("ALLOW_EXTERNAL_API_ACCESS", 		envValue("ALLOW_EXTERNAL_API_ACCESS", 0)); 			//Allow outside access (Non Lan) (1 = true, 0 = false)
define("EXTERNAL_DDNS_URL", 				envValue("EXTERNAL_DDNS_URL", "http://your-address.ddns.net"));

define("REQUIRE_EXTERNAL_API_PASSWORD", 	envValue("REQUIRE_EXTERNAL_API_PASSWORD", 1));		//require a password for external (non lan) use IE for IFTTT? (1 = true, 0 = false)
define("EXTERNAL_API_PASSWORD",  			envValue("EXTERNAL_API_PASSWORD", "P@ssW0rd"));		//set what the password should be
define("RESTRICT_EXTERNAL_PORT",			envValue("RESTRICT_EXTERNAL_PORT", 1));				//if request is an external (API) user, should they only be on a specific port? (1= yes, 2=no)
define("EXTERNAL_PORT",						envValue("EXTERNAL_PORT", 443));					//if you wish to use an alternate external port change this number to the corresponding port number

define("SCHEME", 		(LIGHTING_BRIDGE_PORT == 80) ? 'http' : 'https'); //Don't modify
if( SCHEME == 'http'){
	define("TOKEN","NotRequired"); 
}else{
	if(USE_TOKEN_FILE){
		//load from file
		$tokenFile = dirname(__FILE__) . DIRECTORY_SEPARATOR . "tcp.token";
		if( file_exists($tokenFile) ){
			$token = trim(file_get_contents($tokenFile));
		}else{ $token = ""; }
		define("TOKEN", $token);
	}else{
		define("TOKEN", envValue("TOKEN", "PASTE_TOKEN_HERE_IF_NOT_USING_TOKEN_FILE"));	// paste your token here once you get it - leave empty for 	legacy 
	}
}


define("USE_LOCAL_API_IP", 					envValue("USE_LOCAL_API_IP", 1)); 				/*To do - hook in JS */
define("LOG_DIR",							dirname(__FILE__) . DIRECTORY_SEPARATOR . "logs");


$timezone = envValue("TIMEZONE", "America/New_York");
if( ! @date_default_timezone_set($timezone) ){
	date_default_timezone_set("America/New_York");
}

/*************************************START OF INSERTED CODE FOR SUNRISE SUNSET MOD *************************/
/* 
/* look up your own location at http://latlong.net
/* 
/* for LATITUDE, locations N of equator are positive values, S of equator are negative values
/* for LONGITUDE, locations E of the prime meridian are positive values, W of prime meridian are negative values
/* 
/* You *must* set your time zone correctly, refer to http://php.net/manual/en/timezones.php for the formal list
/* 
/* examples: 	Vancouver, Canada would be LATITUDE 49.28 LONGITUDE -123.12 timezone "America/Vancouver"
/*           	Paris, France would be LATITUDE 48.85 LONGITUDE 2.35 timezone "Europe/Paris"
/* 		Rio de Janeiro, Brazil would be LATITUDE -22.91 LONGITUDE -43.17 timezone "America/Sao_Paulo"
/* 
/* 
 */

define("LATITUDE", envValue("LATITUDE", 43.59));
define("LONGITUDE", envValue("LONGITUDE", -80.24));
/************************************* END OF INSERTED CODE FOR SUNRISE SUNSET MOD **************************/



?>
