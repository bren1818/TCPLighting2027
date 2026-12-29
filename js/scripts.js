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
			 if( val == 1){
				$(light).parents('.device').addClass('light-on');
				var v = light.closest('.device').find('.device-slider').slider( "value" );
				$(light).parents('.device').css('background-color', 'rgba(255,255,0,' + ( v / 100 ) + ')');
			}else{
				$(light).parents('.device').removeClass('light-on');
				$(light).parents('.device').css('background-color','transparent');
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
	
	
	$('#arrayDump').click(function(){
		$(this).toggleClass('toggled');
	});
});
