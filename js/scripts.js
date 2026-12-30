//check API path

$(function(){
	$(document).on('ajaxError', function(event, request){
		window.alert(request.responseJSON?.error || request.responseText || 'Unable to reach the lighting controller.');
	});
	
	$('.room-slider').slider({
		range: "min",
		min: 0,
		max: 100,
		value: 50,
		create: function( event, ui ){
			$(this).slider("option", "value", $(this).attr('data-value') );
		},
		stop: function(event, ui) {
			var room = $(this).closest('.roomContainer');
			$.get("api.php?fx=dim&type=room&uid=" + $(this).attr('data-room-id') + "&val=" + ui.value, function( data ) {
				//console.log( data );
				//$(room).find('.device-slider').each(function(){
				//	$(this).slider('value', ui.value );
				//});
				window.location.reload(true);
			});
		}
	});

	$('.device-slider').slider({
		range: "min",
		min: 0,
		max: 100,
		//value: $(this).attr('data-level'),
		create: function( event, ui ){
			$(this).slider("option", "value", $(this).attr('data-value') );
			if( $(this).parent().hasClass('light-on') && !$(this).parent().hasClass('unplugged') ){
				$(this).parent().css('background-color', 'rgba(255,255,0,' + ( $(this).attr('data-value') / 100 ) + ')');
			}
		},
		stop: function(event, ui) {
			$.get("api.php?fx=dim&type=device&uid=" + $(this).attr('data-device-id') + "&val=" + ui.value, function( data ) {
			  console.log( data );
			  
			  
			});
		},
		slide: function( event, ui ) {
			if( $(this).parent().hasClass('light-on') && !$(this).parent().hasClass('unplugged') ){
				$(this).parent().css('background-color', 'rgba(255,255,0,' + ( ui.value / 100 ) + ')');
			}
		}
	});

	$('.house-slider').slider({
		range: "min",
		min: 0,
		max: 100,
		value: 50,
		stop: function(event, ui) {
			$.get("api.php?fx=dim&type=all&uid=" + $(this).attr('data-device-id') + "&val=" + ui.value, function( data ) {
			  //console.log( data );
			  //set every slider to the new value
			  window.location.reload(true);
			});
		}
	});

	$('button.onOffToggleButton').click(function(event){
		var roomID = $(this).attr('data-room-id');
		var room = $(this).closest('.roomContainer');
		var val = 0;
		if( $(this).hasClass('buttonOn') ){
			val = 1;	
		}
		
		$.get( "api.php?fx=toggle&type=room&uid=" + roomID + "&val=" + val, function( data ) {
			  //console.log( data );
			  $(room).find(' .device').not('.unplugged').each(function(){
				if( val == 1){
					$(this).addClass('light-on');
					var v = $(this).find('.device-slider').slider( "value" );
					$(this).css('background-color', 'rgba(255,255,0,' + ( v / 100 ) + ')');
				}else{
					$(this).removeClass('light-on');
					$(this).css('background-color','transparent');
				}
			});
			  
		});
		
		
	});

	$('button.onOffDeviceToggleButton').click(function(event){
		var DID = $(this).attr('data-device-id');
		var val = 0;
		var light = $(this);
		if( $(this).hasClass('buttonOn') ){
			val = 1;
		}
		
		$.get( "api.php?fx=toggle&type=device&uid=" + DID + "&val=" + val, function( data ) {
			 //console.log( data );
			var $device = $(light).closest('.device');
			if( val == 1){
				$device.addClass('light-on').removeClass('light-off');
				var $slider = $device.find('.device-slider');
				var v = $slider.length ? $slider.slider( "value" ) : 100;
				$device.css('background-color', 'rgba(255,255,0,' + ( v / 100 ) + ')');
			}else{
				$device.removeClass('light-on').addClass('light-off');
				$device.css('background-color','transparent');
			}
			var $meta = $device.find('.fixture-bulb-meta');
			if($meta.length){
				var type = $meta.text().split(' - ')[0];
				$meta.text(type + ' - ' + (val == 1 ? 'On' : 'Off'));
			}
		});
	});

	$('button.onOffHouseToggleButton').click(function(event){
		var DID = $(this).attr('data-device-id');
		var val = 0;
		if( $(this).hasClass('buttonOn') ){
			val = 1;
		}
		
		$.get( "api.php?fx=toggle&type=all&uid=ALL&val=" + val, function( data ) {
			//console.log( data );
			$('.device').not('.unplugged').each(function(){
				if( val == 1){
					$(this).addClass('light-on');
					var v = $(this).find('.device-slider').slider( "value" );
					$(this).css('background-color', 'rgba(255,255,0,' + ( v / 100 ) + ')');
				}else{
					$(this).removeClass('light-on');
					$(this).css('background-color','transparent');
				}
			});
			  
		});
	});
	
	$('.runScene').click(function(event){
		var sid = $(this).attr('data-scene-id');
		var mode = $(this).attr('data-scene-mode');
		
		$.get( "api.php?fx=scene&type=" + mode + "&uid=" + sid, function( data ) {
			console.log( data );
			window.location.reload(true);
		});
	});
	
	
	var $fixture = $('#fixtureComposition');
	if($fixture.length){
		var fixtureId = $fixture.attr('data-fixture-id');
		var $addLedDialog = $('#addLedDialog');
		var $addLedSelect = $('#fixtureAddLedSelect');

		if($addLedDialog.length){
			var dialogButtons = {};
			if($addLedSelect.length){
				dialogButtons['Add Selected'] = function(){
					var bulbs = $addLedSelect.val();
					if(!bulbs || !bulbs.length){
						window.alert('Select at least one LED to add.');
						return;
					}
					var $dialog = $(this);
					var $buttons = $dialog.dialog('widget').find('.ui-dialog-buttonpane button');
					$buttons.prop('disabled', true).addClass('ui-state-disabled');
					$.ajax({
						url: 'api.php',
						type: 'POST',
						dataType: 'json',
						data: { fx: 'fixtureAddBulbs', type: 'fixture', uid: fixtureId, bulbs: bulbs }
					}).done(function(){
						window.location.reload(true);
					}).fail(function(){
						$buttons.prop('disabled', false).removeClass('ui-state-disabled');
					});
				};
				dialogButtons['Cancel'] = function(){
					$(this).dialog('close');
				};
			}else{
				dialogButtons['Close'] = function(){
					$(this).dialog('close');
				};
			}
			$addLedDialog.dialog({
				autoOpen: false,
				modal: true,
				width: Math.min(560, Math.max(280, $(window).width() - 32)),
				maxHeight: Math.max(240, $(window).height() - 120),
				buttons: dialogButtons
			});
		}

		$fixture.on('click', '#addFixtureLed', function(){
			if($addLedDialog.length){
				$addLedSelect.find('option').prop('selected', false);
				$addLedDialog.dialog('open');
			}
		});

		$fixture.on('click', '.fixture-remove-bulb', function(){
			var $button = $(this);
			var componentId = $button.attr('data-device-id');
			var total = $fixture.find('.fixture-bulb-device').length;
			var message = total <= 1
				? 'Removing the last bulb will also delete this fixture. Continue?'
				: 'Remove this bulb from the fixture?';
			if(!window.confirm(message)) return;
			$button.prop('disabled', true);
			$.ajax({
				url: 'api.php',
				type: 'POST',
				dataType: 'json',
				data: { fx: 'fixtureRemoveBulbs', type: 'fixture', uid: fixtureId, bulbs: [componentId] }
			}).done(function(response){
				if(response && response.deletedFixture){
					window.location = 'index.php';
				}else{
					window.location.reload(true);
				}
			}).fail(function(){
				$button.prop('disabled', false);
			});
		});
	}

	$('#arrayDump').click(function(){
		$(this).toggleClass('toggled');
	});
});
