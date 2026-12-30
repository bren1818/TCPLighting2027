<?php

class BridgeException extends RuntimeException {}

class Bridge {
	private $transport;
	private $token;

	public function __construct(string $token, callable $transport){
		$this->token = $token;
		$this->transport = $transport;
	}

	private function xml(array $fields): string {
		$xml = '';
		foreach($fields as $key => $value){
			if(is_int($key)){
				// Repeated elements such as scene devices and commands.
				$xml .= $this->xml($value);
				continue;
			}
			$text = is_array($value) ? $this->xml($value) : htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
			$xml .= "<$key>$text</$key>";
		}
		return $xml;
	}

	public function command(string $name, array $fields = [], bool $batch = false, &$raw = null): array {
		
			$systemXMLPath =   dirname(__FILE__) . DIRECTORY_SEPARATOR . "system.xml";
			$sceneXMLPath  =   dirname(__FILE__) . DIRECTORY_SEPARATOR . "scenes.xml";
		
			if( ($name == "RoomGetCarousel" && ( file_exists( $systemXMLPath ) == true )) || ($name == "SceneGetListDetails" && ( file_exists( $sceneXMLPath ) == true )) 	){
				if( $name == "RoomGetCarousel"  ){
					$xml = json_decode( file_get_contents( $systemXMLPath ) );
				}
				
				if( $name == "SceneGetListDetails"  ){
					$xml = json_decode( file_get_contents( $sceneXMLPath ) );
				}
				
				$result = json_decode(json_encode($xml), true);
				
			}else{
				
				
				
				$data = '<gip>'.$this->xml(['version' => 1, 'token' => $this->token] + $fields).'</gip>';
				$params = ['cmd' => $name, 'data' => $data];
				if($batch){
					$params = ['cmd' => 'GWRBatch', 'data' => "<gwrcmds><gwrcmd><gcmd>$name</gcmd><gdata>$data</gdata></gwrcmd></gwrcmds>", 'fmt' => 'xml'];
				}
				$raw = ($this->transport)(http_build_query($params, '', '&'));
				if($raw === false || trim($raw) === ''){
					throw new BridgeException('No response from the lighting bridge.', 502);
				}
				$xml = simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
				if($xml === false){
					throw new BridgeException('Invalid XML from the lighting bridge.', 502);
				}
				//store for cache if $name is RoomGetCarousel
			
				//write out a cache file, only update this if older than 10 mins OR if a change occurred in API call
				$result = json_decode(json_encode($xml), true);
				
				if($name == "RoomGetCarousel"  ){
					file_put_contents(  $systemXMLPath , json_encode($xml),  LOCK_EX);
				}
				
				if($name == "SceneGetListDetails"  ){
					file_put_contents(  $sceneXMLPath , json_encode($xml),  LOCK_EX);
				}
				
			}
		
		
	
		
		//$result = json_decode(json_encode($xml), true);
		if($batch && !isset($result['gwrcmd'])){
			throw new BridgeException('GWR command not returned. Check the bridge token.', 401);
		}
		if($batch){
			$result = $result['gwrcmd']['gdata']['gip'] ?? null;
		}
		if(!is_array($result) || (isset($result['rc']) && $result['rc'] != 200)){
			throw new BridgeException("Lighting bridge rejected $name.", 502);
		}
		return $result;
	}

	public static function records($value, string $id): array {
		if(!is_array($value)) return [];
		if(isset($value[$id])) return [$value];
		return array_values(array_filter($value, function($item) use ($id){
			return is_array($item) && isset($item[$id]);
		}));
	}

	public static function normalizeDeviceId($id): string {
		if(!is_scalar($id)) throw new InvalidArgumentException('Invalid device ID.');
		$id = trim((string)$id);
		if($id === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $id)){
			throw new InvalidArgumentException('Invalid device ID.');
		}
		return $id;
	}

	public function light(string $id, array $data = []): Light {
		return new Light($this, ['did' => $id] + $data);
	}

	public function fixture(string $id, array $data = []): Fixture {
		return new Fixture($this, ['did' => self::normalizeDeviceId($id)] + $data);
	}

	public function room(string $id, array $data = []): Room {
		return new Room($this, ['rid' => $id] + $data);
	}

	public function roomList(): array {
		$data = $this->command('RoomGetList');
		return self::records($data['room'] ?? [], 'rid');
	}

	public function rooms(): array {
		$data = $this->command('RoomGetCarousel', ['fields' => 'name,image,imageurl,control,power,product,class,realtype,status'], true);
		if(!isset($data['room'])) throw new BridgeException('No room data returned.', 502);
		$rooms = [];
		foreach(self::records($data['room'], 'rid') as $row){
			$rooms[$row['rid']] = $this->room($row['rid'], $row);
		}
		return $rooms;
	}

	public function lights(): array {
		$lights = [];
		foreach($this->rooms() as $room){
			$lights += $room->lights;
		}
		return $lights;
	}

	public function scenes(): array {
		$data = $this->command('SceneGetListDetails', ['bigicon' => 1]);
		return self::records($data['scene'] ?? [], 'sid');
	}

	public function getState(): array {
		$rooms = [];
		foreach($this->rooms() as $room){
			$rooms[] = $room->state();
		}
		$scenes = [];
		foreach($this->scenes() as $scene){
			$scenes[] = ['id' => $scene['sid'], 'name' => $scene['name'], 'icon' => $scene['icon'] ?? '', 'active' => $scene['active'] ?? 0];
		}
		return ['rooms' => $rooms, 'roomCount' => count($rooms), 'scenes' => $scenes, 'sceneCount' => count($scenes)];
	}

	public function createVirtualLight(array $ids, $name, $color, $remote): array {
		$fields = ['color' => $color, 'name' => $name !== '' ? $name : 'NEW Virtual Device'];
		foreach($ids as $id) $fields[] = ['device' => ['did' => $id]];
		if($remote !== '') $fields['other'] = ['rcgroup' => $remote];
		return $this->command('DeviceVirtualCreate', $fields);
	}

	public function virtualDevice(string $id): ?array {
		$data = $this->command('DeviceVirtualGetList', ['did' => self::normalizeDeviceId($id)]);
		$records = self::records($data['virtual'] ?? [], 'did');
		return $records[0] ?? null;
	}

	/**
	 * Return lights that can be assigned to a fixture, keyed by device ID.
	 * Mirrors the original UI: fixtures cannot be nested and only lighting
	 * device node types are eligible.
	 */
	public function bulbCandidates(array $excludeIds = []): array {
		$allowedNodeTypes = [4, 10, 11, 161, 162, 163, 16385, 16386, 16387, 16389, 16390, 16391];
		$excluded = array_fill_keys(array_map('strval', $excludeIds), true);
		$candidates = [];
		foreach($this->rooms() as $room){
			foreach($room->lights as $light){
				$device = $light->data;
				$id = (string)($device['did'] ?? '');
				if($id === '' || isset($excluded[$id])) continue;
				if(($device['prodtype'] ?? '') === 'Light Fixture') continue;
				$nodeType = isset($device['nodetype']) ? (int)$device['nodetype'] : 0;
				if($nodeType === 61440) continue;
				if($nodeType > 0 && !in_array($nodeType, $allowedNodeTypes, true)) continue;
				$candidates[$id] = ['device' => $device, 'room' => $room->data];
			}
		}
		return $candidates;
	}
}

abstract class LightingTarget {
	protected $bridge;
	public $data;

	public function __construct(Bridge $bridge, array $data){
		$this->bridge = $bridge;
		$this->data = $data;
	}

	protected function send(string $action, array $fields = [], &$raw = null): array {
		$id = static::ID;
		return $this->bridge->command(static::PREFIX.$action, [$id => $this->data[$id]] + $fields, false, $raw);
	}

	public function turnOn(bool $fade = false){
		return $this->toggle(true, $fade);
	}

	public function turnOff(bool $fade = false){
		return $this->toggle(false, $fade);
	}

	public function toggle(bool $on, bool $fade = false){
		if($fade){
			$level = $this->brightness();
			$this->send('SendCommand', ['value' => 0, 'type' => 'level'], $start);
		}
		$result = $this->send('SendCommand', ['value' => (int)$on], $power);
		$this->update('state', (int)$on);
		if(!$fade) return $result;
		$this->send('SendCommand', ['value' => $level, 'type' => 'level'], $end);
		$this->update('level', $level);
		return $this instanceof Room ? $start.$power.$end : 'DimFade';
	}

	abstract public function brightness();
	abstract public function isOn(): bool;

	protected function update($key, $value){
		$this->data[$key] = (string)$value;
	}

	public function setLevel($value): array {
		$value = max(0, min(100, $value));
		$result = $this->send('SendCommand', ['value' => $value, 'type' => 'level']);
		$this->update('level', $value);
		return $result;
	}

	public function dim($value): array {
		if(!$this->isOn() || $this instanceof Room) $this->turnOn();
		return $this->setLevel($value);
	}

	public function dimBy($amount): array {
		return $this->setLevel($this->brightness() - $amount);
	}

	public function brightenBy($amount): array {
		if(!$this->isOn() && $this instanceof Light) $this->turnOn();
		return $this->setLevel($this->brightness() + $amount);
	}
}

class Light extends LightingTarget {
	protected const ID = 'did';
	protected const PREFIX = 'Device';
	
	//protected const DEVICE_TYPE = 'LED'; //default for light
	//protected const DEVICE_ROOM = -1;

	public function brightness(){
		return is_numeric($this->data['level'] ?? null) ? (float)$this->data['level'] : 100;
	}

	public function isOn(): bool {
		return ($this->data['state'] ?? 0) > 0;
	}

	public function state(): array {
		$d = $this->data;
		$offline = (int)(($d['offline'] ?? 0) == 1);
		$state = ['id' => $d['did'], 'name' => $d['name'] ?? '', 'prodtype' => $d['prodtype'] ?? '',
			'level' => (int)($d['level'] ?? 0), 'state' => $d['state'] ?? '0',
			'offline' => $offline, 'online' => 1 - $offline];
		if(!empty($d['other']['rcgroup'])) $state['buttonNum'] = $d['other']['rcgroup'];
		return $state;
	}

	public function info(): array {
		return $this->send('GetInfo', ['fields' => 'name,power,product,class,image,control,realtype,other,status']);
	}

	public function rename($name, $color = '', $image = '', $remote = ''): array {
		$fields = ['name' => $name];
		if($color !== '') $fields['color'] = $color;
		if($image !== '') $fields['image'] = $image;
		if($remote !== '') $fields['other'] = ['rcgroup' => $remote];
		$result = $this->send('SetInfo', $fields);
		$this->data['name'] = $name;
		return $result;
	}

	public function delete(bool $full): array {
		return $this->send('Delete', $full ? ['full' => 1] : []);
	}
	
	public function getRoom(){
		return $this->data["colorid"];
	}
	
	public function getRoomName(){
	
	}
	
	public function getDeviceType(){
		return $this->data['prodtype'];
	}
	
	
}

class Fixture extends Light {
	private static function normalizeIds(array $ids): array {
		$normalized = [];
		foreach($ids as $id){
			$id = Bridge::normalizeDeviceId($id);
			$normalized[$id] = $id;
		}
		return array_values($normalized);
	}

	private function componentFields(array $ids): array {
		$fields = ['did' => (string)$this->data['did']];
		foreach($ids as $id) $fields[] = ['device' => ['did' => $id]];
		return $fields;
	}

	public function components(): array {
		$virtual = $this->bridge->virtualDevice((string)$this->data['did']);
		$components = [];
		if(!$virtual) return $components;
		foreach(Bridge::records($virtual['device'] ?? [], 'did') as $device){
			$id = (string)($device['did'] ?? '');
			if($id === '') continue;
			$components[$id] = $this->bridge->light($id, $device);
		}
		return $components;
	}

	public function addBulbs(array $ids): array {
		$ids = self::normalizeIds($ids);
		if(!$ids) throw new InvalidArgumentException('Select at least one bulb to add.');
		$components = $this->components();
		$exclude = array_merge([(string)$this->data['did']], array_map('strval', array_keys($components)));
		$available = $this->bridge->bulbCandidates($exclude);
		foreach($ids as $id){
			if(!isset($available[$id])) throw new InvalidArgumentException('Selected bulb cannot be added to this fixture.');
		}
		return $this->bridge->command('DeviceVirtualDeviceAdd', $this->componentFields($ids));
	}

	public function removeBulbs(array $ids): array {
		$ids = self::normalizeIds($ids);
		if(!$ids) throw new InvalidArgumentException('Select at least one bulb to remove.');
		$components = $this->components();
		$componentIds = array_map('strval', array_keys($components));
		if(array_diff($ids, $componentIds)){
			throw new InvalidArgumentException('Selected bulb is not part of this fixture.');
		}
		$remaining = array_diff($componentIds, $ids);
		if(!$remaining){
			return ['deleted_fixture' => true, 'response' => $this->delete(true)];
		}
		return ['deleted_fixture' => false, 'response' => $this->bridge->command('DeviceVirtualDeviceDelete', $this->componentFields($ids))];
	}
}

class Room extends LightingTarget {
	protected const ID = 'rid';
	protected const PREFIX = 'Room';
	public $lights = [];

	public function __construct(Bridge $bridge, array $data){
		parent::__construct($bridge, $data);
		foreach(Bridge::records($data['device'] ?? [], 'did') as $device){
			$this->lights[$device['did']] = $bridge->light($device['did'], $device);
		}
	}

	protected function update($key, $value){
		parent::update($key, $value);
		foreach($this->lights as $light) $light->update($key, $value);
	}

	public function isOn(): bool {
		foreach($this->lights as $light){
			if($light->isOn()) return true;
		}
		return !$this->lights && !empty($this->data['state']);
	}

	public function brightness(){
		if(!$this->lights) return $this->data['level'] ?? 100;
		$total = 0;
		foreach($this->lights as $light) $total += $light->brightness();
		return $total / count($this->lights);
	}

	public function state(): array {
		$devices = [];
		$on = 0;
		foreach($this->lights as $light){
			$deviceState = $light->state();
			if(($deviceState['prodtype'] ?? '') === 'Light Fixture'){
				$components = [];
				$fixture = $this->bridge->fixture((string)$light->data['did'], $light->data);
				foreach($fixture->components() as $component){
					$components[] = $component->state();
				}
				$deviceState['components'] = $components;
			}
			$devices[] = $deviceState;
			$on += (int)$light->isOn();
		}
		$count = count($devices);
		return ['room_id' => $this->data['rid'], 'name' => $this->data['name'] ?? '',
			'color' => $this->data['color'] ?? null, 'colorid' => $this->data['colorid'] ?? null,
			'brightness' => $count ? (int)(array_sum(array_column($devices, 'level')) / $count) : 0,
			'state' => $count ? $on / $count : 0, 'devices' => $devices, 'devicesCount' => $count];
	}

	public function info(): array {
		return $this->send('GetInfoAll', ['fields' => 'name,power,product,class,image,imageurl,control,other']);
	}

	public function rename($name, $color = ''): array {
		$fields = ['name' => $name];
		if($color !== '') $fields['colorid'] = $color;
		$result = $this->send('SetInfo', $fields);
		$this->data['name'] = $name;
		return $result;
	}
}

class Scene {
	private $bridge;
	private $id;

	public function __construct(Bridge $bridge, string $id){
		$this->bridge = $bridge;
		$this->id = $id;
	}

	public function run(string $mode): array {
		$fields = ['sid' => $this->id];
		if($mode === 'on' || $mode === 'off'){
			$fields['val'] = (int)($mode === 'on');
		}elseif($mode !== 'run'){
			throw new InvalidArgumentException('No Scene mode specified');
		}
		return $this->bridge->command('SceneRun', $fields);
	}

	public function delete(): array {
		return $this->bridge->command('SceneDelete', ['sid' => $this->id]);
	}

	public function save(array $input): array {
		$schedule = $input['schedule'] ?? [];
		$fields = ['sid' => $this->id === '-1' ? 0 : $this->id, 'active' => $input['active'] ?? 1,
			'name' => $input['name'] ?? 'New Scene', 'type' => $schedule ? 'schedulecustom' : 'manualcustom', 'islocal' => 1];
		if($schedule){
			$fields['every'] = $schedule['every'];
			foreach(['starttime', 'stoptime'] as $key){
				if(($schedule[$key] ?? -1) != -1) $fields[$key] = $schedule[$key];
			}
		}
		$fields['icon'] = 'images/scene/'.$input['icon'];
		foreach(['rooms' => 'R', 'devices' => 'D'] as $group => $type){
			foreach($input[$group] ?? [] as $item){
				$fields[] = ['device' => ['id' => $item[$type === 'R' ? 'rid' : 'did'], 'type' => $type,
					['cmd' => ['type' => 'power', 'value' => $item['toggled']]],
					['cmd' => ['type' => 'level', 'value' => $item['value']]]]];
			}
		}
		return $this->bridge->command('SceneCreateEdit', $fields);
	}

	public function state(){
		foreach($this->bridge->scenes() as $scene){
			if((string)$scene['sid'] !== $this->id) continue;
			$members = Bridge::records($scene['device'] ?? [], 'id');
			$rooms = $this->bridge->rooms();
			$lights = [];
			foreach($rooms as $room) $lights += $room->lights;
			$on = 0;
			foreach($members as $member){
				$targets = $member['type'] === 'R' ? $rooms : $lights;
				$id = $member['id'];
				if(isset($targets[$id]) && $targets[$id]->isOn()) $on++;
			}
			return $members ? $on / count($members) : 0;
		}
		return 0;
	}
}
