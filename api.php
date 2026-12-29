<?php
	include "include.php";
 
	global $REMOTE_IP;
	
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
				echo json_encode(['success' => 1, 'scene' => $UID, 'fx' => $function, 'resp' => $scene->run($type)]);
			}
			exit;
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
			echo json_encode(['success' => 1, 'devices' => count($targets), 'fx' => $function, 'val' => $val]);
			exit;
		}
		if(!isset($targets[$UID])) throw new InvalidArgumentException("Unknown $type ID");
		$target = $targets[$UID];
		switch($function){
			case 'toggle':
				$result = $target->toggle($on, $fade);
				$val = $type === 'room' && $fade ? $target->brightness() : (int)$on;
				break;
			case 'dim': $result = $target->dim($val); break;
			case 'dimby': $result = $target->dimBy($val); break;
			case 'brightenby': $result = $target->brightenBy($val); break;
		}
		echo json_encode($type === 'room'
			? ['room' => $UID, 'fx' => $function, 'val' => $val, 'return' => $result]
			: [$function => $val, 'device' => $UID, 'return' => $result]);
	}catch(InvalidArgumentException | BridgeException $e){
		http_response_code($e instanceof BridgeException ? $e->getCode() : 400);
		APILog($e->getMessage());
		echo json_encode(['error' => $e->getMessage()]);
	}
