<?php
include "include.php";




pageHeader("TCP Lighting Controller", "index");

/*
 *
 * TCP Ligthing Web UI 
 * 
 */

if( TOKEN != "" ){
	
	try {
		$rooms = $bridge->rooms();
	}catch(BridgeException $e){
		if($e->getCode() !== 401){
			echo '<p>'.htmlspecialchars($e->getMessage()).'</p>';
			pageFooter();
			exit;
		}
		echo '<p>GWR Command not returned, this likely indicates your token is expired, or invalid.<p>';
		echo '<p>Remove token and try regenerating a new one.</p>';
		
		//unlink old token file
		if( file_exists("tcp.token") ){
			if( unlink("tcp.token") ){
				echo "<p>Successfully deleted expired token file</p>";
			}
		}
		
		if(USE_TOKEN_FILE){
			echo '<p>If you are continuously seeing this message, ensure the folder is writeable or that tcp.token is writeable</p>';
		}
		
		pageFooter();
		exit;
	}
	
	$deviceCount = 0;
	foreach($rooms as $target){
		$room = $target->data;
		$deviceCount += count($target->lights);
		echo '<div class="roomContainer" data-room-id="'. $room["rid"].'">';
		echo '<div class="room-color room-color-'.$room['colorid'].'"><div class="room-name">'.$room["name"].' - '.count($target->lights).' device(s)</div><a class="info" href="info.php?rid='.$room["rid"].'"><img src="css/images/info.png"/></a></div>';
		if($target->lights){
			echo '<div class="devices room-devices">';
				$unplugged = 0;
				foreach($target->lights as $light){
					$device = $light->data;
					$isFixture = (($device['prodtype'] ?? "") == 'Light Fixture');
					$fixtureDeviceCount = null;
					if($isFixture){
						try {
							$fixtureDeviceCount = count($bridge->fixture($device['did'], $device)->components());
						}catch(InvalidArgumentException | BridgeException $e){
							$fixtureDeviceCount = null;
						}
					}
					$typeLabel = $device['prodtype'];
					if($isFixture && $fixtureDeviceCount !== null){
						$typeLabel .= ' - '.$fixtureDeviceCount.' '.($fixtureDeviceCount == 1 ? 'device' : 'devices');
					}
					echo '<div class="'.( (isset($device['offline']) && $device['offline'] == 1) ? 'unplugged' : 'plugged' ).' device '.($device['state'] == 1 ? 'light-on' : 'light-off' ).' '.($isFixture ? 'light-fixture' : '' ).'" data-device-id="'.$device['did'].'">'; //power > 0 then enabled 
						//level = brightness
						//state = on or off
						
						if( isset($device['offline']) && $device['offline'] == 1){ $unplugged++; }
						
						if( isset($device["other"]) && isset( $device["other"]["rcgroup"] ) && $device["other"]["rcgroup"] != null &&  $device["other"]["rcgroup"]  <= 4 ){
							echo '<div class="control-button">'.$device["other"]["rcgroup"].'</div>';
						}								
						
						echo '<p class="device-name"><b>'.$device['name'].'</b> ('.$typeLabel.') <a href="info.php?did='.$device['did'].'"><img src="css/images/info.png"/></a></p>';
						echo '<p class="on-off-buttons"><button data-device-id="'.$device['did'].'" class="onOffDeviceToggleButton buttonOn">On</button> | <button data-device-id="'.$device['did'].'" class="onOffDeviceToggleButton buttonOff">Off</button></p>';
						echo '<p>Brightness:</p>';
						echo '<div class="device-slider" data-value="'.(isset($device['level']) ? $device['level'] : 100).'" data-device-id="'. $device["did"].'"></div>';
					echo '</div>';
				}
			echo '</div>';
		}else{
			echo '<p>No devices in this room.</p>';
		}
		// dont render if not more than 1 device, or all devices unplugged
		if( count($target->lights) > 1 && $unplugged != count($target->lights) ){
			echo '<div class="room-controls">';
				echo 'Room Brightness: <div class="room-slider" data-value="'.$target->brightness().'" data-room-id="'. $room["rid"].'"></div>';
				echo 'Room <button data-room-id="'. $room["rid"].'" class="onOffToggleButton buttonOn">On</button> | <button data-room-id="'. $room["rid"].'" class="onOffToggleButton buttonOff">Off</button>';
			echo '</div>';
		}
		echo '</div>';
	}
	
	
	if( $deviceCount > 0 ){
		echo '<div class="roomContainer">';
			echo '<div class="room-color" style="background-color: #ccc;"><div class="room-name">Home Controller</div></div>';
			
			//echo '<h1>Home</h1>';
			echo '<div class="home-devices">';
				echo '<p><img src="css/images/scene/home.png"><br /><br /></p>';
				echo '<p><button data-device-id="all" class="onOffHouseToggleButton buttonOn">On</button> | <button data-device-id="all" class="onOffHouseToggleButton buttonOff">Off</button></p>';
				
			echo '</div>';
			
			echo '<div class="home-controls">';	
				echo '<p>Brightness:</p>';
				echo '<div class="house-slider" data-device-id="all"></div>';
			echo '</div>';
		echo '</div>';
	}
	
	
	echo '<div id="scenes" class="roomContainer">';
		echo '<div class="room-color" style="background-color: #ccc;"><div class="room-name">Scenes</div></div>';
	
		$scenes = $bridge->scenes();
		echo '<div class="scene-list">';
			for($x = 0; $x < sizeof($scenes); $x++){
				?>
				<div class="scene-container" id="scene-id-<?php echo $scenes[$x]["sid"]; ?>">
                	<div class="scene-info"><a href="scenescreatedit.php?SID=<?php echo $scenes[$x]["sid"]; ?>"><img src="css/images/info.png"/></a></div>
					<p><b><?php echo $scenes[$x]["name"]; ?></b></p>
					<p><img src="css/<?php echo $scenes[$x]["icon"]; ?>" /> <?php echo ($scenes[$x]["active"] == 0 ? "&#10074;&#10074; (deactivated)" : "" )  ?></p>
					<p>
                        <button data-scene-mode="run" data-scene-id="<?php echo $scenes[$x]["sid"]; ?>" class="runScene" <?php echo $scenes[$x]["active"] == 0 ? "disabled" : ""; ?>>Run Scene</button> 
                        <button data-scene-mode="off" data-scene-id="<?php echo $scenes[$x]["sid"]; ?>" class="runScene" <?php echo $scenes[$x]["active"] == 0 ? "disabled" : ""; ?>>Scene Devices Off</button> 
                        <button data-scene-mode="on" data-scene-id="<?php echo $scenes[$x]["sid"]; ?>" class="runScene" <?php echo $scenes[$x]["active"] == 0 ? "disabled" : ""; ?>>Scene Devices On</button>
                    </p>
				</div>
				<?php
			}
			
			?>
			<div class="scene-container" id="scene-id--1">
				<div class="scene-info"><a href="scenescreatedit.php?SID=-1"><img src="css/images/info.png"/></a></div>
				<p><a href="scenescreatedit.php?SID=-1"><b>Create New</b></a></p>
				<p><img src="css/images/scene/bolt.png" /></p>
			</div>
			<?php
		echo "</div>";
	echo '</div>';
	
	
}else{
	echo '<div class="roomContainer" style="padding:20px;">';
	echo "<h2>If you are seeing this, you haven't generated your token yet.</h2>";
	$bridgeIP = getLightingBridgeIP();
	echo '<p>Auto-detected Lighting Bridge IP: <b>'.htmlspecialchars($bridgeIP ? $bridgeIP : 'Not found').'</b></p>';
	
	$CMD = "cmd=GWRLogin&data=<gip><version>1</version><email>".USER_EMAIL."</email><password>".USER_PASSWORD."</password></gip>&fmt=xml";
		
	$result = getCurlReturn($CMD);
	$tokenArray = xmlToArray($result);
	
	
	if( !isset($tokenArray["token"]) ){
		echo '<p>Could not fetch token. Ensure you have the correct IP for your bridge and that you have hit the <b>sync</b> button before running this.</p>';
		if(USE_TOKEN_FILE){
			echo '<p>Since you are not using the token file option, ensure you paste your token as TOKEN in the .env file.</p>';
		}
		echo '<p><img src="/css/images/syncgateway.png" /></p>';
	}else{ 
		if(USE_TOKEN_FILE){
			$tokenFile = "tcp.token";
			$tokenDir = getcwd() ?: __DIR__;
			$canWriteToken = file_exists($tokenFile) ? is_writable($tokenFile) : is_writable($tokenDir);

			if( ! $canWriteToken ){
				//Try to make the directory (and token file, if present) writable
				@chmod($tokenDir, 0777);
				if( file_exists($tokenFile) ){
					@chmod($tokenFile, 0666);
				}
				clearstatcache();
				$canWriteToken = file_exists($tokenFile) ? is_writable($tokenFile) : is_writable($tokenDir);
			}

			if( ! $canWriteToken ){
				if( ! is_writable($tokenDir) ){
					echo '<p><b>Warning:</b> Attempted to make the directory <b>'.htmlspecialchars($tokenDir).'</b> writable, but failed. <b>tcp.token</b> could not be saved. Please make the directory writable and reload this page.</p>';
				}else{
					echo '<p><b>Warning:</b> Attempted to make <b>tcp.token</b> writable, but failed. Please make it writable and reload this page.</p>';
				}
				echo '<p><img src="/css/images/syncgateway.png" /></p>';
			}else{
				ob_clean();
				if( @file_put_contents($tokenFile, $tokenArray["token"]) === false ){
					echo '<p><b>Warning:</b> Attempted to make the directory <b>'.htmlspecialchars($tokenDir).'</b> writable, but failed to save <b>tcp.token</b>. Please make the directory writable and reload this page.</p>';
					echo '<p><img src="/css/images/syncgateway.png" /></p>';
				}else{
					header("Location: index.php");
					exit;
				}
			}
		}else{
			echo "<p>Result Token: <b>".$tokenArray["token"]."</b> save this token as TOKEN in the .env file.</p><p>Full response: | ".htmlentities($result)." | - note this has been turned to html entities for legibility.<p>";
			echo '<p><img src="/css/images/syncgateway.png" /></p>';
		}
	}
	echo '</div>';
} 

pageFooter();
?>
