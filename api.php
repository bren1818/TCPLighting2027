<?php
	include "include.php";
 
	global $REMOTE_IP;

	function clearSystemCache(): void {
		$path = __DIR__.DIRECTORY_SEPARATOR.'system.xml';
		if(is_file($path)){
			@unlink($path);
		}
	}
	
	if( REQUIRE_EXTERNAL_API_PASSWORD && ! isLocalIPAddress($REMOTE_IP)){
		$password = 		isset($_REQUEST['password']) ? $_REQUEST['password'] : "";		//passed password
		if( $password != EXTERNAL_API_PASSWORD ){
			//invalid password
			echo "Invalid API Password";
			APILog("Attempted API Access, invalid or no password provided.");
			exit;
		}
	}
	
	if( RESTRICT_EXTERNAL_PORT == 1 && ! isLocalIPAddress($REMOTE_IP) ){
		if( $_SERVER['SERVER_PORT'] != EXTERNAL_PORT ){
			echo "Invalid Port";
			APILog("Attempted API Access on invalid port");			
			exit;
		}
	}
 
	$function = isset($_REQUEST['fx']) ? $_REQUEST['fx'] : ""; 		    //Toggle or Brightness
	$type = 	isset($_REQUEST['type']) ? $_REQUEST['type'] : "";		//Device or Room or Bridge or Scene?
	$UID = 		isset($_REQUEST['uid']) ? $_REQUEST['uid'] : "";		//DeviceID or Room ID
	$val = 		isset($_REQUEST['val']) ? $_REQUEST['val'] : "";		//DeviceID or Room ID
	
	//function setname, type room/device $uid -> device/room id, $val is the name
	
	try {
		
		
		
		if($function === 'getState'){
			header('Content-Type: application/json');
			$state = $bridge->getState();
			echo json_encode($state);
			exit;
		}
		
		//type == room
		//do names
		if($type == "Room"){
			$device = $bridge->room($UID)->info();
			APILog('- '.$function." " . $type . " : " . $UID . " (Room: ".$device["name"].") Value: " . $val);
		}
		
		if($type == "device"){
			$device = $bridge->light($UID)->info();
			APILog('- '.$function." " . $device["prodtype"] . " : " . $UID . " (Device: ".$device["name"].") Value: " . $val);
		}
		
		//Scene
		if($function == "scene"){
			$scenes = $bridge->scenes();
			
			foreach($scenes as $scene){
				if( $scene["sid"] == $UID ){
					APILog('- '.$function." : " . $type . " : ".$scene["name"]."");
					break;
				}
			}
		}
		
		if($type == "all"){
			
			APILog('- '. $function. ' '. $type . ' to: ' . (( $val == 1) ? 'on' : ( ($val == 0) ? 'off' : $val . '% brightness' )) );
		}
		
		if($function === 'getDeviceState' || $function === 'getRoomState'){
			$targets = $function === 'getDeviceState' ? $bridge->lights() : $bridge->rooms();
			echo isset($targets[$UID]) ? (int)$targets[$UID]->isOn() : -1;
			exit;
		}
		if($function === 'scene' || $function === 'getSceneState'){
			if($UID === '') throw new InvalidArgumentException('No Scene ID specified');
			$scene = new Scene($bridge, $UID);
			if($function === 'getSceneState'){
				echo $scene->state();
			}else{
				$response = $scene->run($type);
				clearSystemCache();
				echo json_encode(['success' => 1, 'scene' => $UID, 'fx' => $function, 'resp' => $response]);
			}
			exit;
		}
		
		//delete the system cache if modifying anything else
		//$systemXMLPath =   dirname(__FILE__) . DIRECTORY_SEPARATOR . "system.xml";
		//if( ( file_exists( $sceneXMLPath ) == true ) ){
		//	unlink( $systemXMLPath );
		//}
	
		
		if(in_array($function, ['fixtureComponents', 'fixtureAddBulbs', 'fixtureRemoveBulbs'], true)){
			header('Content-Type: application/json');
			if($UID === '') throw new InvalidArgumentException('No fixture ID specified.');
			$fixtureId = Bridge::normalizeDeviceId($UID);
			$fixture = $bridge->fixture($fixtureId);
			$info = $bridge->light($fixtureId)->info();
			if(($info['prodtype'] ?? '') !== 'Light Fixture'){
				throw new InvalidArgumentException('Device is not a Light Fixture.');
			}
			$fixture->data = ['did' => $fixtureId] + $info;
			$fixtureName = $info['name'] ?? $fixtureId;

			if($function === 'fixtureComponents'){
				$components = [];
				foreach($fixture->components() as $componentId => $component){
					$d = $component->data;
					$components[] = [
						'id' => (string)$d['did'],
						'name' => $d['name'] ?? '',
						'prodtype' => $d['prodtype'] ?? '',
						'state' => (int)($d['state'] ?? 0),
						'level' => (int)($d['level'] ?? 0),
						'offline' => (int)(($d['offline'] ?? 0) == 1)
					];
				}
				$available = [];
				$exclude = array_merge([$fixtureId], array_column($components, 'id'));
				foreach($bridge->bulbCandidates($exclude) as $id => $entry){
					$available[] = [
						'id' => (string)$id,
						'name' => $entry['device']['name'] ?? '',
						'prodtype' => $entry['device']['prodtype'] ?? '',
						'room' => $entry['room']['name'] ?? ''
					];
				}
				echo json_encode(['fixture' => $fixtureId, 'name' => $fixtureName,
					'components' => $components, 'available' => $available]);
				exit;
			}

			if(strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new InvalidArgumentException('POST required.');
			$rawBulbs = $_POST['bulbs'] ?? [];
			if(!is_array($rawBulbs)){
				$rawBulbs = preg_split('/\s*,\s*/', (string)$rawBulbs, -1, PREG_SPLIT_NO_EMPTY);
			}
			$bulbs = [];
			foreach($rawBulbs as $bulbId){
				$bulbId = Bridge::normalizeDeviceId($bulbId);
				$bulbs[$bulbId] = $bulbId;
			}
			$bulbs = array_values($bulbs);
			if(!$bulbs) throw new InvalidArgumentException('Select at least one bulb.');

			if($function === 'fixtureAddBulbs'){
				APILog('- fixtureAddBulbs Light Fixture : '.$fixtureId.' (Fixture: '.$fixtureName.') Bulbs: '.implode(',', $bulbs));
				$result = $fixture->addBulbs($bulbs);
				clearSystemCache();
				echo json_encode(['success' => 1, 'fixture' => $fixtureId, 'fx' => $function,
					'bulbs' => $bulbs, 'return' => $result]);
				exit;
			}

			if($function === 'fixtureRemoveBulbs'){
				APILog('- fixtureRemoveBulbs Light Fixture : '.$fixtureId.' (Fixture: '.$fixtureName.') Bulbs: '.implode(',', $bulbs));
				$result = $fixture->removeBulbs($bulbs);
				clearSystemCache();
				echo json_encode(['success' => 1, 'fixture' => $fixtureId, 'fx' => $function,
					'bulbs' => $bulbs, 'deletedFixture' => !empty($result['deleted_fixture']),
					'return' => $result['response']]);
				exit;
			}
		}

		if($UID === '' || !is_numeric($val) || !in_array($type, ['device', 'room', 'all'], true)){
			throw new InvalidArgumentException('argument empty or invalid. Required: fx, type, UID, val');
		}
		if(!in_array($function, ['toggle', 'dim', 'dimby', 'brightenby'], true)){
			throw new InvalidArgumentException('unknown function, required: toggle | dim | dimby | brightenby');
		}
		$val = max(0, min(100, $val));
		$on = $val > 0;
		$fade = $on ? FORCE_FADE_ON : FORCE_FADE_OFF;
		$targets = $type === 'room' ? $bridge->rooms() : $bridge->lights();
		if($type === 'all'){
			if(!$targets) throw new InvalidArgumentException('no devices in home');
			foreach($targets as $light){
				if($function === 'toggle'){
					if($light->isOn() !== $on) $light->toggle($on, $fade);
				}elseif($function === 'brightenby'){
					$light->brightenBy($val);
				}else{
					// Whole-house dimming sets the level before restoring power.
					if($function === 'dim') $light->setLevel($val);
					else $light->dimBy($val);
					if(!$light->isOn()) $light->turnOn();
				}
			}
			clearSystemCache();
			echo json_encode(['success' => 1, 'devices' => count($targets), 'fx' => $function, 'val' => $val]);
			exit;
		}
		if(isset($targets[$UID])){
			$target = $targets[$UID];
		}elseif($type === 'device' && isset($device) && is_array($device)){
			// Fixture components are not returned as room devices, but are still
			// directly addressable by their device ID.
			$target = $bridge->light($UID, $device);
		}else{
			throw new InvalidArgumentException("Unknown $type ID");
		}
		switch($function){
			case 'toggle':
				$result = $target->toggle($on, $fade);
				$val = $type === 'room' && $fade ? $target->brightness() : (int)$on;
				break;
			case 'dim': $result = $target->dim($val); break;
			case 'dimby': $result = $target->dimBy($val); break;
			case 'brightenby': $result = $target->brightenBy($val); break;
		}
		clearSystemCache();
		echo json_encode($type === 'room'
			? ['room' => $UID, 'fx' => $function, 'val' => $val, 'return' => $result]
			: [$function => $val, 'device' => $UID, 'return' => $result]);
	}catch(InvalidArgumentException | BridgeException $e){
		http_response_code($e instanceof BridgeException ? $e->getCode() : 400);
		APILog($e->getMessage());
		echo json_encode(['error' => $e->getMessage()]);
	}
