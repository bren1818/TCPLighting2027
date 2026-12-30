<?php
/*
 *
 * PHP includes
 *
 */
 error_reporting(0);
 
include "config.inc.php";
require_once __DIR__.'/Bridge.php';
$bridge = new Bridge(TOKEN, 'getCurlReturn');
set_exception_handler(function(Throwable $error){
	if(!($error instanceof BridgeException)) throw $error;
	error_log($error->getMessage());
	if(!headers_sent()) http_response_code($error->getCode());
	echo htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8');
});


function isLocalIPAddress($IPAddress){
    if($IPAddress == '127.0.0.1'){return true;} 
    return ( !filter_var($IPAddress, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) );
}

$REMOTE_IP = getenv('HTTP_CLIENT_IP')?: getenv('HTTP_X_FORWARDED_FOR')?: getenv('HTTP_X_FORWARDED')?: getenv('HTTP_FORWARDED_FOR')?: getenv('HTTP_FORWARDED')?: getenv('REMOTE_ADDR');

$CURRENT_PAGE_SCRIPT = basename($_SERVER["SCRIPT_FILENAME"], '.php');

/*Function to Print Array without empty nested arrays*/
function pa($array){
	$removeEmptyArrays = function($value) use (&$removeEmptyArrays){
		if( ! is_array($value) ){
			return $value;
		}
		foreach( $value as $key => $item ){
			if( is_array($item) ){
				$value[$key] = $removeEmptyArrays($item);
				if( $value[$key] === array() ){
					unset($value[$key]);
				}
			}
		}
		return $value;
	};
	$array = $removeEmptyArrays($array);
	echo '<pre>'.print_r($array,true).'</pre>';
}

function isPrivateIPv4($ip){
	if( ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ){
		return false;
	}
	return (bool)preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)/', $ip);
}

function getLocalSubnetPrefixes(){
	$localIPs = array();

	if( ! empty($_SERVER['SERVER_ADDR']) ){
		$localIPs[] = $_SERVER['SERVER_ADDR'];
	}

	$hostname = gethostname();
	if( $hostname ){
		$resolved = @gethostbynamel($hostname);
		if( is_array($resolved) ){
			$localIPs = array_merge($localIPs, $resolved);
		}
	}

	//Ask the OS which local address would be used for outbound traffic (no packets are actually sent)
	if( function_exists('socket_create') ){
		$sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		if( $sock ){
			if( @socket_connect($sock, '8.8.8.8', 53) ){
				$addr = '';
				if( @socket_getsockname($sock, $addr) ){
					$localIPs[] = $addr;
				}
			}
			@socket_close($sock);
		}
	}

	$prefixes = array();
	foreach( $localIPs as $ip ){
		if( isPrivateIPv4($ip) ){
			$parts = explode('.', $ip);
			$prefixes[$parts[0].'.'.$parts[1].'.'.$parts[2]] = true;
		}
	}
	return array_keys($prefixes);
}

function findHostsWithOpenPort($candidateIPs, $port, $timeoutMs = null){
	if( $timeoutMs === null ){ $timeoutMs = defined('BRIDGE_DISCOVERY_TIMEOUT_MS') ? BRIDGE_DISCOVERY_TIMEOUT_MS : 400; }

	$found = array();
	$queue = array_values(array_unique($candidateIPs));

	foreach( array_chunk($queue, 64) as $batch ){
		$sockets = array();
		foreach( $batch as $ip ){
			if( ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ){
				continue;
			}
			$errno = 0;
			$errstr = '';
			$sock = @stream_socket_client("tcp://".$ip.":".$port, $errno, $errstr, 0, STREAM_CLIENT_ASYNC_CONNECT);
			if( $sock ){
				stream_set_blocking($sock, false);
				$sockets[(int)$sock] = array('sock' => $sock, 'ip' => $ip);
			}
		}

		if( empty($sockets) ){
			continue;
		}

		$deadline = microtime(true) + ($timeoutMs / 1000);
		while( ! empty($sockets) && microtime(true) < $deadline ){
			$read = null;
			$except = null;
			$write = array();
			foreach( $sockets as $entry ){
				$write[] = $entry['sock'];
			}
			$ready = @stream_select($read, $write, $except, 0, 50000);
			if( $ready === false ){
				break;
			}
			if( $ready > 0 ){
				foreach( $write as $sock ){
					$id = (int)$sock;
					if( ! isset($sockets[$id]) ){
						continue;
					}
					if( @stream_socket_get_name($sock, true) !== false ){
						$found[] = $sockets[$id]['ip'];
					}
					@fclose($sock);
					unset($sockets[$id]);
				}
			}
		}

		foreach( $sockets as $entry ){
			@fclose($entry['sock']);
		}
	}

	return $found;
}

function probeLightingBridges($candidateIPs, $port = null, $timeoutMs = null){
	if( $port === null ){ $port = LIGHTING_BRIDGE_PORT; }
	if( $timeoutMs === null ){ $timeoutMs = defined('BRIDGE_DISCOVERY_TIMEOUT_MS') ? BRIDGE_DISCOVERY_TIMEOUT_MS : 400; }

	$scheme = ($port == 80) ? 'http' : 'https';
	$postData = "cmd=GWRBatch&data=<gwrcmds><gwrcmd><gcmd>GWRGetInfo</gcmd><gdata><gip><version>1</version><token></token></gip></gdata></gwrcmd></gwrcmds>&fmt=xml";
	$found = array();
	$queue = array_values(array_unique($candidateIPs));
	$batchSize = 64;
	$connectTimeoutMs = max(1500, $timeoutMs * 3);
	$totalTimeoutMs = max(3000, $timeoutMs * 8);

	$mh = curl_multi_init();
	$handles = array();

	while( ! empty($queue) || ! empty($handles) ){
		while( ! empty($queue) && count($handles) < $batchSize ){
			$ip = array_shift($queue);
			if( ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ){
				continue;
			}

			$ch = curl_init();
			$options = array(
				CURLOPT_URL => $scheme."://".$ip.":".$port."/gwr/gop.php",
				CURLOPT_POST => true,
				CURLOPT_POSTFIELDS => $postData,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
				CURLOPT_TIMEOUT_MS => $totalTimeoutMs,
				CURLOPT_SSL_VERIFYPEER => false,
				CURLOPT_SSL_VERIFYHOST => 0,
				CURLOPT_SSL_CIPHER_LIST => 'DEFAULT:!DH' //Older bridge firmware uses a DH key that modern OpenSSL rejects
			);
			curl_setopt_array($ch, $options);
			curl_multi_add_handle($mh, $ch);
			$handles[(int)$ch] = array('ch' => $ch, 'ip' => $ip);
		}

		if( empty($handles) ){
			break;
		}

		do {
			$status = curl_multi_exec($mh, $running);
			if( $running && $status == CURLM_OK ){
				$selected = curl_multi_select($mh, 0.2);
				if( $selected == -1 ){
					usleep(10000);
				}
			}
		} while( $running && $status == CURLM_OK );

		foreach( $handles as $handle ){
			$body = curl_multi_getcontent($handle['ch']);
			if( is_string($body) && preg_match('/<gip\b[^>]*>.*?<\/gip>/is', $body) ){
				$found[] = $handle['ip'];
			}
			curl_multi_remove_handle($mh, $handle['ch']);
			//deprecated
			//curl_close($handle['ch']);
		}
		$handles = array();
	}

	curl_multi_close($mh);
	return $found;
}

function readLightingBridgeIPFile($file){
	if( ! is_file($file) || ! is_readable($file) ){
		return false;
	}
	$contents = @file_get_contents($file);
	if( $contents === false ){
		return false;
	}
	$parts = preg_split('/\r\n|\r|\n/', trim($contents));
	$ip = isset($parts[0]) ? trim($parts[0]) : '';
	return $ip !== '' ? $ip : false;
}

function saveLightingBridgeIP($file, $ip){
	@file_put_contents($file, $ip.PHP_EOL, LOCK_EX);
}

function isValidLightingBridgeIP($ip, $port = null){
	if( ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ){
		return false;
	}
	$found = probeLightingBridges(array($ip), $port);
	return ! empty($found);
}

function discoverLightingBridge($port = null, $useCache = true){
	if( $port === null ){ $port = LIGHTING_BRIDGE_PORT; }

	$cacheFile = defined('BRIDGE_DISCOVERY_CACHE_FILE') ? BRIDGE_DISCOVERY_CACHE_FILE : dirname(__FILE__) . DIRECTORY_SEPARATOR . "tcp.ip";

	//Use the cached tcp.ip only when it still resolves to the lighting bridge.
	if( $useCache ){
		$cachedIP = readLightingBridgeIPFile($cacheFile);
		if( $cachedIP !== false && isValidLightingBridgeIP($cachedIP, $port) ){
			return $cachedIP;
		}
	}

	$candidateIPs = array();
	foreach( getLocalSubnetPrefixes() as $prefix ){
		for( $host = 1; $host <= 254; $host++ ){
			$candidateIPs[] = $prefix.".".$host;
		}
	}

	if( empty($candidateIPs) ){
		return false;
	}

	$openIPs = findHostsWithOpenPort($candidateIPs, $port);
	if( empty($openIPs) ){
		return false;
	}

	$found = probeLightingBridges($openIPs, $port);
	if( ! empty($found) ){
		$ip = $found[0];
		saveLightingBridgeIP($cacheFile, $ip);
		APILog('Bridge IP Found at: '.$ip);
		return $ip;
	}
	return false;
}

function getLightingBridgeIP($forceRediscover = false){
	static $resolvedIP = null;

	if( $resolvedIP !== null && ! $forceRediscover ){
		return $resolvedIP;
	}

	$port = LIGHTING_BRIDGE_PORT;
	$cacheFile = defined('BRIDGE_DISCOVERY_CACHE_FILE') ? BRIDGE_DISCOVERY_CACHE_FILE : dirname(__FILE__) . DIRECTORY_SEPARATOR . "tcp.ip";

	//Use the configured IP when it is a valid lighting bridge.
	$configuredIP = trim((string)LIGTHING_BRIDGE_IP);
	if( $configuredIP !== '' && strtolower($configuredIP) !== 'auto' && isValidLightingBridgeIP($configuredIP, $port) ){
		saveLightingBridgeIP($cacheFile, $configuredIP);
		return $resolvedIP = $configuredIP;
	}

	//Fall back to tcp.ip when it exists and still points at the lighting bridge.
	if( ! $forceRediscover ){
		$cachedIP = readLightingBridgeIPFile($cacheFile);
		if( $cachedIP !== false && isValidLightingBridgeIP($cachedIP, $port) ){
			return $resolvedIP = $cachedIP;
		}
	}

	//Otherwise discover the bridge and overwrite tcp.ip when one is found.
	$discoveredIP = discoverLightingBridge($port, false);
	if( $discoveredIP !== false ){
		saveLightingBridgeIP($cacheFile, $discoveredIP);
		return $resolvedIP = $discoveredIP;
	}

	return $resolvedIP = false;
}

function getCurlReturn($postDataString){
	$bridgeIP = getLightingBridgeIP();
	if( ! $bridgeIP ){
		return false;
	}

	$URL = SCHEME."://".$bridgeIP.":".LIGHTING_BRIDGE_PORT."/gwr/gop.php";
	
	$ch = curl_init();
	curl_setopt($ch, CURLOPT_URL, $URL);
	curl_setopt($ch, CURLOPT_POST, true);
	curl_setopt($ch, CURLOPT_POSTFIELDS, $postDataString);
	if (SCHEME == 'https') {
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
		//Older bridge firmware uses a DH key that modern OpenSSL rejects
		curl_setopt($ch, CURLOPT_SSL_CIPHER_LIST, 'DEFAULT:!DH');
	}
	
	
	

	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	
	$result = curl_exec($ch);
	// not needed php 8.5
	//curl_close($ch);
	
	return $result;
}

function xmlToArray($string){
	$xml = simplexml_load_string($string);
	$json = json_encode($xml);
	$array = json_decode($json,TRUE);
	
	return $array;
}


function pageHeader($title, string $page){
	?>
<!DOCTYPE html>
<html lang="en">
<head>
	<title>TCP Control Script</title>
	<link rel="apple-touch-icon" sizes="180x180" href="css/favicons/apple-touch-icon.png">
	<link rel="icon" type="image/png" href="css/favicons/favicon-32x32.png" sizes="32x32">
	<link rel="icon" type="image/png" href="css/favicons/favicon-16x16.png" sizes="16x16">
	<link rel="manifest" href="css/favicons/manifest.json">
	<link rel="mask-icon" href="css/favicons/safari-pinned-tab.svg" color="#5bbad5">
	<link rel="shortcut icon" href="css/favicons/favicon.ico">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta name="apple-mobile-web-app-title" content="TCP Lighting">
	<meta name="application-name" content="TCP Lighting">
	<meta name="msapplication-config" content="css/favicons/browserconfig.xml">
	<meta name="theme-color" content="#ffffff">
	<link rel="stylesheet" href="css/jquery-ui.min.css" />
	<link rel="stylesheet" href="css/style.css" />
	<script src="js/jquery.min.js"></script>
	<script src="js/jquery-ui.min.js"></script>
	<script src="js/libs.js"></script>
	<script>
		//local IP
		<?php
			if( USE_LOCAL_API_IP ){
				global $REMOTE_IP;
				if( isLocalIPAddress($REMOTE_IP) ){
					?>
					var API_IP = '<?php echo LOCAL_URL; ?>';
					<?php
				}else{
				?>
				var API_IP = '<?php echo $_SERVER['REQUEST_URI']; ?>';
				<?php
				}
			}else{
			?>
			var API_IP = '<?php echo $_SERVER['REQUEST_URI']; ?>';
			<?php
			}
		?>
	</script>
	<script src="js/scripts.js"></script>
    
	<title><?php echo $title; ?></title>
</head>
<body class="<?php echo htmlspecialchars($page, ENT_QUOTES, 'UTF-8'); ?>">
<nav id="headerBar">
	
	
	<a href="index.php">Home</a>
		
	<a target="_blank" href="https://github.com/bren1818/TCPLightingWebInterface">GitHub Link</a>
    <!--<a target="_blank" href="https://github.com/bren1818/TCPLightingWebInterface/wiki">Wiki</a>-->
    <a href="queryBuilder.php">IFTTT Query Builder</a>
	<?php if( LOG_ACTIONS == 1 || LOG_API_CALLS == 1){
		echo '<a href="viewLogs.php">View Logs</a>';
	}
	?>
</nav>
	<?php
}

function pageFooter(){
?>
	<nav id="toolBar"><a href="scheduler.php">Lighting Scheduler</a> <a href="createDevice.php">Create Fixture</a> <a href="setDateTime.php">Set Bridge Date Time</a> <a href="discoverBulbs.php">Find New Bulbs</a> <a target="_blank" href="MQTTListener.php">MQTT Broker</a></nav>
</body>
</html>	
	<?php
}

if( ! file_exists(LOG_DIR)  ){
	mkdir(  LOG_DIR, 0755, true);
}

function APILog($string){
	if( LOG_API_CALLS == 1 ){
		$logFile = LOG_DIR . DIRECTORY_SEPARATOR . "API-Request.log";
		$line = date('Y-m-d H:i:s ') . $string;
		$cutoff = strtotime('-1 month');

		$handle = @fopen($logFile, 'c+');
		if( $handle ){
			if( flock($handle, LOCK_EX) ){
				$contents = stream_get_contents($handle);
				$kept = array();
				if( is_string($contents) && $contents !== '' ){
					$lines = preg_split('/\r\n|\r|\n/', $contents);
					foreach( $lines as $existingLine ){
						if( $existingLine === '' ){
							continue;
						}
						//Keep only entries from the last month (rolling log).
						if( preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $existingLine, $matches) ){
							$timestamp = strtotime($matches[1]);
							if( $timestamp !== false && $timestamp >= $cutoff ){
								$kept[] = $existingLine;
							}
						}
					}
				}
				$kept[] = $line;
				ftruncate($handle, 0);
				rewind($handle);
				fwrite($handle, implode(PHP_EOL, $kept) . PHP_EOL);
				fflush($handle);
				flock($handle, LOCK_UN);
			}
			fclose($handle);
		}
	}
}

function SCHEDLog($string){
	if( LOG_ACTIONS == 1 ){
		file_put_contents(  LOG_DIR . DIRECTORY_SEPARATOR . "Schedule-Actioned.log", date('Y-m-d H:i:s '). $string . "\n", FILE_APPEND | LOCK_EX);
	}
}

function generateRandomString($length = 10) {
    $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $charactersLength = strlen($characters);
    $randomString = '';
    for ($i = 0; $i < $length; $i++) {
        $randomString .= $characters[rand(0, $charactersLength - 1)];
    }
    return $randomString;
}

/*do some checks based on parameters above*/
if( ALLOW_EXTERNAL_API_ACCESS == 1 ){
	//allow external
}else{
	//if not allowing external access, check you're a local IP
	if( ! isLocalIPAddress($REMOTE_IP) ){
		//if not local you can only hit the API
		if(  $CURRENT_PAGE_SCRIPT != "api" ){
			echo "This application is restricted to the internal network.";
			exit;
		}
	}
}

?>
