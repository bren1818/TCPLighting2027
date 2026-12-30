<?php
/*
 *
 * TCP Ligthing Web UI Info Script - By Brendon Irwin
 * This is called from the main index page and expects a ?rid or ?did
 */

include "include.php";

$ROOM_COLOURS = [];
foreach($bridge->roomList() as $room){
	$ROOM_COLOURS[ $room["colorid"] ]["name"]    =  $room["name"];
	$ROOM_COLOURS[ $room["colorid"] ]["hex"]     =  $room["color"];
	$ROOM_COLOURS[ $room["colorid"] ]["colorid"] =  $room["colorid"];
	$ROOM_COLOURS[ $room["colorid"] ]["image"]   =  $room["img"];
	$ROOM_COLOURS[ $room["colorid"] ]["room"]    =  $room["rid"];
}

//}

if (strtoupper($_SERVER['REQUEST_METHOD']) == 'GET'){
		if(isset($_GET['delete']) && $_GET['delete'] != "" ){
		/*
		 if (this.full != null && this.full.length() > 0 && this.full.equalsIgnoreCase("1")) {
            fullDelete = "<full>1</full>";
        }
        dataString = String.format("<gip><version>1</version><token>%s</token><did>%s</did>%s</gip>", new Object[]{xmlEscape(this.token), xmlEscape(this.did), fullDelete});
        this.postData.add(new BasicNameValuePair("cmd", "DeviceDelete"));
        this.postData.add(new BasicNameValuePair("data", dataString));
		*/
		
		$did        = $_REQUEST['delete'];
		$fullDelete =  $_REQUEST['fullDelete'];
		
		$array = $bridge->light($did)->delete($fullDelete == 1);
		
		
		
		echo json_encode( array("delete" => $did, "fullDelete" => $fullDelete, "Result" => $array) );
		
	}
}
	
	
if (strtoupper($_SERVER['REQUEST_METHOD']) == 'POST'){
	
	if(isset($_POST['did']) && $_POST['did'] != "" ){
		$did    = $_POST['did'];
		$name   = $_POST['name'];
		$color  = $_POST['color'];
		$remote = $_POST['remote'];
		$imdata = "";
		
		if( isset($_FILES["image"]) && $_FILES["image"]["tmp_name"] != "" ){ 	
			$imageFileType = pathinfo( basename($_FILES["image"]["name"]) ,PATHINFO_EXTENSION);
			$check = getimagesize($_FILES["image"]["tmp_name"]);
			if($check !== false) {
				if ($_FILES["image"]["size"] > 500000) {
					echo "Sorry, your file is too large.";
				}else{
					if($imageFileType != "jpg" && $imageFileType != "png" && $imageFileType != "jpeg" && $imageFileType != "gif" ) {
						echo "Sorry, only JPG, JPEG, PNG & GIF files are allowed.";
					}else{
						//needs to be 100 x 100?
						$imdata = base64_encode( file_get_contents($_FILES["image"]["tmp_name"] ) );      
						//echo $imdata;
						echo '<p><img src="data:image/png;base64,'.$imdata.'" /></p>';
					//	$imdata = "data:image/png;base64,".$imdata;
					//	$imdata = htmlentities($imdata);
					}
				}
			}
		}		
		
		
		
		$array = $bridge->light($did)->rename($name, $color, $imdata, $remote);
		if( $array['rc'] == 200){
			//echo "Updated Successfully";
		}
		
		header("Location: info.php?did=".$did);
	}
	
	if(isset($_POST['rid']) && $_POST['rid'] != "" ){
		$rid   = $_POST['rid'];
		$name  =  $_POST['name'];
		$color = $_POST['color'];
		
		
		$bridge->room($rid)->rename($name, $color);
	/*
        if (this.type != null) {
            dataString.append(String.format("<type>%s</type>", new Object[]{xmlEscape(this.type)}));
        }
	*/
		
	
		header("Location: info.php?rid=".$rid);
	
		
	}
	

	
	
}


if( isset($_REQUEST['did']) && $_REQUEST['did'] != "" ){
	$did = $_REQUEST['did'];
	pageHeader("TCP Lighting Controller - Device Controller - Device: ".$did, "info");
	?>

	<?php
	echo '<div class="roomContainer" style="background-color: #fff; padding: 20px; border: 1px solid #000;">';
	//echo '<h2>Device Info</h2>';
	//echo '<p><b>Device ID:'.$did.'</b></p>';
	
	$device = $bridge->light($did)->info();
	$device['did'] = $did;
	$isFixture = (($device['prodtype'] ?? '') === 'Light Fixture');
	$fixtureComponents = [];
	$fixtureAvailable = [];
	$fixtureLoadError = '';
	if($isFixture){
		try {
			$fixture = $bridge->fixture($did, $device);
			$fixtureComponents = $fixture->components();
			$exclude = array_merge([$did], array_map('strval', array_keys($fixtureComponents)));
			$fixtureAvailable = $bridge->bulbCandidates($exclude);
		}catch(InvalidArgumentException | BridgeException $e){
			$fixtureLoadError = $e->getMessage();
		}
	}
	$esc = function($value){ return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); };

	?>
	<script>
		$(function(){
			$('#deleteDevice').click(function(){
				var did = $(this).attr('data-deviceID');
				var c = confirm("Are you sure you wish to delete the device?");
				if(c){
					//var fd = confirm("Do you want to 'Full' Delete? - No puts device into detection mode and will add it to first room");
					//if(fd) { fd = 1; }else{ fd = 0; }
					var fd = 0;
					
					$.get( "info.php?delete=" + did + "&fullDelete=" + fd, function( data ) {
						console.log( data );
						window.location = "index.php";
					});
				}
			});
		});
	</script>
	<form method="post" action="info.php" enctype="multipart/form-data">
		<fieldset>
			<legend>Update Device</legend>
		<?php
		if( isset( $device["image"] ) && ! is_array( $device["image"]) ){
			echo '<p><img src="data:image/png;base64,'.$device["image"].'" /></p>';
		}
		?>
		<label for="name">Name: <input name="name" id="name" value="<?php echo htmlspecialchars($device["name"], ENT_QUOTES); ?>" /></label><br />
		<label for="did">Device ID: <?php echo $did; ?></label><br />
		<label for="deviceType">Device Type: <?php echo $device["prodtype"]; ?></label><br />
		<label for="image">Image: <input type="file" name="image" id="image"></label><br />
		<label for="color">Color: 
			<select name="color">
				<option value="">Pick Colour</option>
				<option value="0" <?php echo ($device["colorid"] == 0 ? "selected" : ""); ?>>Black <?php echo isset( $ROOM_COLOURS[0] ) ?  ' ('.$ROOM_COLOURS[0]['name'].')' : ''; ?></option>
				<option value="1" <?php echo ($device["colorid"] == 1 ? "selected" : ""); ?>>Green <?php echo isset( $ROOM_COLOURS[1] ) ?  ' ('.$ROOM_COLOURS[1]['name'].')' : ''; ?></option>
				<option value="2" <?php echo ($device["colorid"] == 2 ? "selected" : ""); ?>>Dark Blue <?php echo isset( $ROOM_COLOURS[2] ) ?  ' ('.$ROOM_COLOURS[2]['name'].')' : ''; ?></option>
				<option value="3" <?php echo ($device["colorid"] == 3 ? "selected" : ""); ?>>Red <?php echo isset( $ROOM_COLOURS[3] ) ?  ' ('.$ROOM_COLOURS[3]['name'].')' : ''; ?></option>
				<option value="4" <?php echo ($device["colorid"] == 4 ? "selected" : ""); ?>>Yellow <?php echo isset( $ROOM_COLOURS[4] ) ?  ' ('.$ROOM_COLOURS[4]['name'].')' : ''; ?></option>
				<option value="5" <?php echo ($device["colorid"] == 5 ? "selected" : ""); ?>>Purple <?php echo isset( $ROOM_COLOURS[5] ) ?  ' ('.$ROOM_COLOURS[5]['name'].')' : ''; ?></option>
				<option value="6" <?php echo ($device["colorid"] == 6 ? "selected" : ""); ?>>Orange <?php echo isset( $ROOM_COLOURS[6] ) ?  ' ('.$ROOM_COLOURS[6]['name'].')' : ''; ?></option>
				<option value="7" <?php echo ($device["colorid"] == 7 ? "selected" : ""); ?>>Light Blue <?php echo isset( $ROOM_COLOURS[7] ) ?  ' ('.$ROOM_COLOURS[7]['name'].')' : ''; ?></option>
				<option value="8" <?php echo ($device["colorid"] == 8 ? "selected" : ""); ?>>Pink <?php echo isset( $ROOM_COLOURS[8] ) ?  ' ('.$ROOM_COLOURS[8]['name'].')' : ''; ?></option>
			</select> 
		</label><br />
		<?php
		$color = $device["colorid"];
		if( isset( $ROOM_COLOURS[$color] ) ){
		?>
			<label for="room">Room: 
			<?php echo '<a href="info.php?rid='.$ROOM_COLOURS[$color]['room'].'">'.$ROOM_COLOURS[$color]['name'].'</a>'; ?>
			</label>
		<?php
		}
		?>
		<br />
		<label for="remote">Assigned Remote Control Button: <br />
		<?php
			if( isset($device['other']['rcgroup']) &&  $device['other']['rcgroup'] != "" ){
				$rcID = $device['other']['rcgroup'];
			}else{
				$rcID = "";
			}
		?>
			<select name="remote">
				<option value="">Not Specified / No remote</option>
				<option value="1" <?php echo ($rcID == 1 ? " Selected" : ""  ); ?>>Button 1</option>
				<option value="2" <?php echo ($rcID == 2 ? " Selected" : ""  ); ?>>Button 2</option>
				<option value="3" <?php echo ($rcID == 3 ? " Selected" : ""  ); ?>>Button 3</option>
				<option value="4" <?php echo ($rcID == 4 ? " Selected" : ""  ); ?>>Button 4</option>
			</select><br />
			<img id="remote" style="display: none;" src="<?php echo LOCAL_URL; ?>/css/images/remote.png" />
		</label><br />
		
		<input type="hidden" name="did" value="<?php echo $did; ?>" /><br />
		<input type="submit" value="SAVE" />
		</fieldset>
	</form>
	<?php
	echo '<div class="devices">';
		echo '<div class="room-devices">';
			//$device = $device;
			echo '<div class="'.( (isset($device['offline']) && $device['offline'] == 1) ? 'unplugged' : 'plugged' ).' device '.($device['state'] == 1 ? 'light-on' : 'light-off' ).' '.($isFixture ? 'light-fixture' : '' ).'" data-device-id="'.$device['did'].'">'; //power > 0 then enabled 
				//level = brightness
				//state = on or off
				echo '<p style="display: block !important">'.$device['name'].'</p>';
				if( isset($device['offline']) && $device['offline'] != 1 ){
					echo '<button data-device-id="'.$device['did'].'" class="onOffDeviceToggleButton buttonOn">On</button> | <button data-device-id="'.$device['did'].'" class="onOffDeviceToggleButton buttonOff">Off</button>';
				}
				echo '<div class="clear"></div>';
				echo '<p>Brightness:</p>';
				echo '<div class="device-slider" data-value="'.(isset($device['level']) ? $device['level'] : 100).'" data-device-id="'. $device["did"].'"></div>';
			echo '</div>';
		echo '</div>';
		
		//do we bother having different verbage for 'disassembling fixtures'?
		?>
			<button id="deleteDevice" data-deviceID="<?php echo $device['did'];  ?>">Remove <?php echo $device['prodtype']; ?></button>
		<?php
	echo '</div>';
	
	if($isFixture){
		echo '<fieldset class="fixture-composition" id="fixtureComposition" data-fixture-id="'.$esc($did).'">';
		echo '<legend>Fixture Bulbs ('.count($fixtureComponents).')</legend>';
		if($fixtureLoadError !== ''){
			echo '<p class="fixture-error">Unable to load fixture bulbs: '.$esc($fixtureLoadError).'</p>';
		}else{
			echo '<div class="fixture-section-header">';
			echo '<p class="fixture-help">Control each bulb individually, remove it from this fixture, or add another LED.</p>';
			echo '<button type="button" id="addFixtureLed">Add LED</button>';
			echo '</div>';
			if($fixtureComponents){
				echo '<div class="devices fixture-devices">';
				foreach($fixtureComponents as $componentId => $component){
					$cd = $component->data;
					$offline = !empty($cd['offline']) && $cd['offline'] == 1;
					$isOn = isset($cd['state']) && $cd['state'] == 1;
					$stateLabel = $offline ? 'Offline' : ($isOn ? 'On' : 'Off');
					$meta = trim(($cd['prodtype'] ?? 'Device').' - '.$stateLabel, ' -');
					echo '<div class="fixture-bulb-device device '.($isOn ? 'light-on' : 'light-off').' '.($offline ? 'fixture-bulb-offline' : '').'" data-device-id="'.$esc($componentId).'">';
					echo '<p class="fixture-bulb-name">'.$esc($cd['name'] ?? ('Device '.$componentId)).'</p>';
					echo '<p class="fixture-bulb-meta">'.$esc($meta).'</p>';
					echo '<div class="fixture-bulb-actions">';
					echo '<button type="button" class="fixture-remove-bulb" data-device-id="'.$esc($componentId).'">Remove from fixture</button>';
					echo '<button type="button" data-device-id="'.$esc($componentId).'" class="onOffDeviceToggleButton buttonOn">On</button>';
					echo '<button type="button" data-device-id="'.$esc($componentId).'" class="onOffDeviceToggleButton buttonOff">Off</button>';
					echo '</div>';
					echo '</div>';
				}
				echo '</div>';
			}else{
				echo '<p class="fixture-empty">No bulbs are currently assigned to this fixture.</p>';
			}
			echo '<div id="addLedDialog" class="fixture-dialog" title="Add LED" style="display:none;">';
			if($fixtureAvailable){
				echo '<p>Select one or more LEDs to add to <strong>'.$esc($device['name'] ?? $did).'</strong>.</p>';
				echo '<label for="fixtureAddLedSelect">Available LEDs</label>';
				echo '<select id="fixtureAddLedSelect" name="fixtureAddLed[]" multiple="multiple" size="10">';
				foreach($fixtureAvailable as $availableId => $entry){
					$ad = $entry['device'];
					$roomName = $entry['room']['name'] ?? '';
					$label = trim(($ad['prodtype'] ?? 'LED').' - '.($ad['name'] ?? ('Device '.$availableId)).($roomName !== '' ? ' ('.$roomName.')' : ''));
					echo '<option value="'.$esc($availableId).'">'.$esc($label).'</option>';
				}
				echo '</select>';
				echo '<p class="fixture-dialog-hint">Use Ctrl/Cmd-click to select more than one LED.</p>';
			}else{
				echo '<p class="fixture-empty">No compatible LEDs are available to add. Fixtures cannot be added to a fixture.</p>';
			}
			echo '</div>';
		}
		echo '</fieldset>';
	}
	?>
	</div>
	<div id="arrayDump" class="roomContainer" style="padding: 20px;">
	<?php
	pa( $device );
	?>
	</div>
	<?php
	pageFooter();
}
	
if( isset($_REQUEST['rid']) && $_REQUEST['rid'] != "" ){	
	$rid = $_REQUEST['rid'];
	pageHeader("TCP Lighting Controller - Room Controller - Room: ".$rid, "info");
	
	$room = $bridge->room($rid)->info();
	
	
	echo '<div class="roomContainer" style="background-color: #fff; padding: 20px; border: 1px solid #000; margin-top: 20px;">';
	?>
	<form method="post" action="info.php" enctype="multipart/form-data">
		<fieldset>
			<legend>Update Room</legend>
			<?php	

			echo '<h3>&lsquo;'.$room["name"].'&rsquo; - Room ID: '.$rid.'</h3>';
			?>
			<input type="hidden" name="rid" value="<?php echo $rid; ?>" />
			
			<p><label for="name">Name: <input name="name" id="name" value="<?php echo htmlspecialchars($room["name"], ENT_QUOTES); ?>" /></label></p>
			
			<p><label for="color">Color: 
			<select name="color">
				<option value="0" <?php echo ($room["colorid"] == 0 ? "selected" : ""); ?>>Black <?php echo isset( $ROOM_COLOURS[0] ) ?  ' ('.$ROOM_COLOURS[0]['name'].')' : ''; ?></option>
				<option value="1" <?php echo ($room["colorid"] == 1 ? "selected" : ""); ?>>Green <?php echo isset( $ROOM_COLOURS[1] ) ?  ' ('.$ROOM_COLOURS[1]['name'].')' : ''; ?></option>
				<option value="2" <?php echo ($room["colorid"] == 2 ? "selected" : ""); ?>>Dark Blue <?php echo isset( $ROOM_COLOURS[2] ) ?  ' ('.$ROOM_COLOURS[2]['name'].')' : ''; ?></option>
				<option value="3" <?php echo ($room["colorid"] == 3 ? "selected" : ""); ?>>Red <?php echo isset( $ROOM_COLOURS[3] ) ?  ' ('.$ROOM_COLOURS[3]['name'].')' : ''; ?></option>
				<option value="4" <?php echo ($room["colorid"] == 4 ? "selected" : ""); ?>>Yellow <?php echo isset( $ROOM_COLOURS[4] ) ?  ' ('.$ROOM_COLOURS[4]['name'].')' : ''; ?></option>
				<option value="5" <?php echo ($room["colorid"] == 5 ? "selected" : ""); ?>>Purple <?php echo isset( $ROOM_COLOURS[5] ) ?  ' ('.$ROOM_COLOURS[5]['name'].')' : ''; ?></option>
				<option value="6" <?php echo ($room["colorid"] == 6 ? "selected" : ""); ?>>Orange <?php echo isset( $ROOM_COLOURS[6] ) ?  ' ('.$ROOM_COLOURS[6]['name'].')' : ''; ?></option>
				<option value="7" <?php echo ($room["colorid"] == 7 ? "selected" : ""); ?>>Light Blue <?php echo isset( $ROOM_COLOURS[7] ) ?  ' ('.$ROOM_COLOURS[7]['name'].')' : ''; ?></option>
				<option value="8" <?php echo ($room["colorid"] == 8 ? "selected" : ""); ?>>Pink <?php echo isset( $ROOM_COLOURS[8] ) ?  ' ('.$ROOM_COLOURS[8]['name'].')' : ''; ?></option>
			</select> 
			<?php
				if( isset($ROOM_COLOURS[ $room["colorid"] ]) ){
					echo '<div style="display: inline-block; background-color: #'.$ROOM_COLOURS[ $room["colorid"] ]["hex"].'; padding: 5px;">'.$ROOM_COLOURS[ $room["colorid"] ]["hex"].'</div>'; 
				}
			?>
		</label></p>
		
	
		<input type="submit" value="UPDATE" />
		</fieldset>
		</form>
			<?php
			//echo '<div class="roomContainer" data-room-id="'. $rid.'" style="margin-top:20px;">';
			$target = $bridge->room($rid, $room);
			
			if($target->lights){
					//echo '<p>Room Devices:</p>';?>
					<fieldset>
					<legend>Room Devices</legend>
					<?php
					echo '<div class="devices room-devices">';
					foreach($target->lights as $light){
						$device = $light->data;
						
						echo '<div class="'.( (isset($device['offline']) && $device['offline'] == 1) ? 'unplugged' : 'plugged' ).' device '.($device['state'] == 1 ? 'light-on' : 'light-off' ).' '.($device['prodtype'] == 'Light Fixture' ? 'light-fixture' : '' ).'" data-device-id="'.$device['did'].'">'; //power > 0 then enabled 
							//level = brightness
							//state = on or off

							echo '<p style="display: block !important;">'.$device['name'].' <a href="info.php?did='.$device['did'].'"><img src="css/images/info.png"/></a></p>';
							if( isset($device['offline']) && $device['offline'] != 1 ){
								echo '<button data-device-id="'.$device['did'].'" class="onOffDeviceToggleButton buttonOn">On</button> | <button data-device-id="'.$device['did'].'" class="onOffDeviceToggleButton buttonOff">Off</button>';
							}
							echo '<div class="clear"></div>';
							echo '<p>Brightness:</p>';
							echo '<div class="device-slider" data-value="'.(isset($device['level']) ? $device['level'] : 100).'" data-device-id="'. $device["did"].'"></div>';
						echo '</div>';
						
					}
					echo '</div>';
					
				echo '<div class="room-controls">';
				echo 'Room Brightness: <div class="room-slider" data-value="'.$target->brightness().'" data-room-id="'. $rid.'"></div>';
				echo 'Room <button data-room-id="'. $room["rid"].'" class="onOffToggleButton buttonOn">On</button> | <button data-room-id="'. $room["rid"].'" class="onOffToggleButton buttonOff">Off</button>';
				echo '</div>';
				echo '</fieldset>';
			}else{
				echo '<p>No devices in this room.</p>';
			}
		//echo '</div>';
	//echo '</div>';

	
	?>
	<div id="arrayDump" class="roomContainer" style="padding: 20px; margin: 10px 0;">
	<?php
	pa( $room );
	?>
	</div>
	<?php
	
	pageFooter();
}
?>