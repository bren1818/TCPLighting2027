<?php
	include "include.php";
	pageHeader("TCP Lighting Controller", "discoverBulbs");
	ob_flush();
	flush ();  
	
	function getDeviceIDs(){
		global $bridge;
		return array_column(array_column($bridge->lights(), 'data'), 'did');
	}
	
	$BASE_DEVICES = getDeviceIDs();
	$NOW_DEVICES = array();
	ob_flush();
	flush (); 
	echo '<div class="roomContainer" style="padding: 20px;">';
	
		echo "<p>Current State: ".sizeof($BASE_DEVICES)." Devices.</p>";
		echo "<p>Searching for new devices...</p>";
		$array = $bridge->command("GatewayInclusionStart");
		
		
		echo "<p>";
		for( $x = 0; $x < 10; $x ++ ){
		
			$array = $bridge->command("GatewayInclusionProgressGet");
			echo ".";
			ob_flush();
			flush (); 
			sleep (1);
			
		}
		echo "</p>";
		
			ob_flush();
			flush (); 
			
			$array = $bridge->command("GatewayInclusionStop");
			
			
			sleep (5);
			
			$NOW_DEVICES = getDeviceIDs();
			
			if( sizeof($NOW_DEVICES) > sizeof($BASE_DEVICES) ){

				echo "<p><b>FOUND ". ( $BASE_COUNT - sizeof($BASE_DEVICES) ). " Devices</p>";
			
				pa( array_diff($BASE_DEVICES, $NOW_DEVICES) );
			}
			
			echo "<p>Final Result: ".sizeof($NOW_DEVICES).". You may need to run this more than once to discover the bulbs. They will be auto-added to your system. </p>";
			//pa( $NOW_DEVICES);
	
	
		echo '</div>';

	pageFooter();

?>

   