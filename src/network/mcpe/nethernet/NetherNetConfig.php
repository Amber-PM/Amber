<?php

/*
 *
 *     _             _               
 *    / \   _ __ ___ | |__   ___ _ __ 
 *   / _ \ | '_ ` _ \| '_ \ / _ \ '__|
 *  / ___ \| | | | | | |_) |  __/ |   
 * /_/   \_\_| |_| |_|_.__/ \___|_|   
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author AmberPM Team
 * @link https://github.com/Amber-PM/Amber
 *
 *
 */
declare(strict_types=1);

namespace pocketmine\network\mcpe\nethernet;

use amber\nethernet\identity\ClientIdentityVerifier;
use amber\nethernet\identity\ClientServerIdentityHandler;
use amber\nethernet\identity\IdentityHandler;
use amber\nethernet\identity\ServerIdentity;
use amber\nethernet\backend\ExtRtcPeer;
use amber\nethernet\backend\ExtWebRtcPeer;
use amber\nethernet\backend\WebRtcPeer;
use amber\nethernet\signaling\ProxyProtocol;
use amber\nethernet\signaling\TlsConfig;
use amber\nethernet\TransportConfig;
use pocketmine\network\mcpe\auth\AuthKeyProvider;
use pocketmine\utils\TextFormat;
use Symfony\Component\Filesystem\Path;

final class NetherNetConfig{
	// keep library defaults for small servers and budget for configured capacity
	private const POLL_MESSAGES_FLOOR = 512;
	private const POLL_MESSAGES_PER_CONNECTION = 4;
	private const POLL_BYTES_FLOOR = 8 * 1024 * 1024;
	private const POLL_BYTES_PER_CONNECTION = 64 * 1024;

	/** @param array<string, mixed> $settings */
	private function __construct(private array $settings, private string $dataPath){}

	/** @param array<string, mixed> $settings */
	public static function fromArray(array $settings, string $dataPath, int $serverPort = 19132, string $serverIp = '0.0.0.0', string $motd = 'self') : ?self{
		$enabled = $settings['enabled'] ?? true;
		if(!is_bool($enabled)){ throw new \InvalidArgumentException('network.nethernet.enabled must be a boolean'); }
		if(!$enabled){ return null; }
		$port = $settings['signaling-port'] ?? $serverPort;
		// 0 lets the os pick like server-port 0 does
		if(!is_int($port) || $port < 0 || $port > 65535){ throw new \InvalidArgumentException('NetherNet signaling-port must be between 0 and 65535'); }
		$address = $settings['bind-address'] ?? $serverIp;
		if(!is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false){ throw new \InvalidArgumentException('NetherNet bind-address must be a numeric IPv4 or IPv6 address'); }
		$settings['bind'] ??= 'tcp://' . (str_contains($address, ':') ? '[' . $address . ']' : $address) . ':' . $port;
		foreach(['operator-domain', 'private-key-file'] as $name){
			if(($settings[$name] ?? '') === ''){ unset($settings[$name]); }
		}
		$domain = trim(strtolower(preg_replace('/[^a-zA-Z0-9-]+/', '-', TextFormat::clean($motd))), '-');
		$settings['operator-domain'] ??= trim(substr($domain, 0, 63), '-') ?: 'self';
		foreach(['bind', 'operator-domain'] as $name){
			$value = $settings[$name] ?? null;
			if(!is_string($value) || $value === '' || strlen($value) > 1024 || preg_match('/[\x00-\x1f]/', $value)){
				throw new \InvalidArgumentException('NetherNet requires a bounded ' . $name . ' string');
			}
		}
		if(preg_match('~^tcp://([0-9.]+|\[[0-9a-fA-F:.]+\]):([0-9]{1,5})$~D', $settings['bind'], $parts) !== 1 || filter_var(trim($parts[1], '[]'), FILTER_VALIDATE_IP) === false || (int) $parts[2] > 65535){
			throw new \InvalidArgumentException('NetherNet bind must be a numeric TCP endpoint');
		}
		$keys = $settings['trusted-key-files'] ?? [];
		if(!is_array($keys) || count($keys) > 8){ throw new \InvalidArgumentException('NetherNet trusted-key-files must be a map of at most 8 keys'); }
		foreach($keys as $kid => $file){
			if(!is_string($kid) || $kid === '' || strlen($kid) > 256 || preg_match('/[\x00-\x1f]/', $kid) || !is_string($file) || $file === '' || strlen($file) > 1024){
				throw new \InvalidArgumentException('NetherNet trusted-key-files must map nonempty key IDs to local PEM paths');
			}
		}
		$settings['trusted-key-files'] = $keys;
		// panels and containers pass the forwarded port and public ip as env
		$envPort = getenv('AMBER_NETHERNET_PORT');
		if($envPort !== false && $envPort !== ''){
			if(preg_match('/^[1-9][0-9]{0,4}$/D', $envPort) !== 1 || (int) $envPort > 65535){ throw new \InvalidArgumentException('AMBER_NETHERNET_PORT must be a UDP port between 1 and 65535'); }
			$settings['ice-port-range'] = [(int) $envPort, (int) $envPort];
			$settings['ice-udp-mux'] = true;
		}
		$envAddress = getenv('AMBER_NETHERNET_PUBLIC_IP');
		if($envAddress !== false && $envAddress !== ''){ $settings['advertised-address'] = $envAddress; }
		$range = $settings['ice-port-range'] ?? [20000, 20127];
		if(!is_array($range) || !array_is_list($range) || count($range) !== 2 || !is_int($range[0]) || !is_int($range[1]) || $range[0] < 1 || $range[1] > 65535 || $range[0] > $range[1]){
			throw new \InvalidArgumentException('NetherNet ice-port-range must contain an ordered pair of UDP ports between 1 and 65535');
		}
		$settings['ice-port-range'] = $range;
		$iceBind = $settings['ice-bind-address'] ?? trim($parts[1], '[]');
		if(!is_string($iceBind) || filter_var($iceBind, FILTER_VALIDATE_IP) === false){ throw new \InvalidArgumentException('NetherNet ice-bind-address must be numeric'); }
		$settings['ice-bind-address'] = $iceBind;
		$mux = $settings['ice-udp-mux'] ?? false;
		if(!is_bool($mux)){ throw new \InvalidArgumentException('NetherNet ice-udp-mux must be a boolean'); }
		// fail at startup, not on the first player
		if($mux){ ExtRtcPeer::assertMuxOptions($range[0], $range[1], $iceBind, PHP_OS_FAMILY === 'Windows'); }
		$settings['ice-udp-mux'] = $mux;
		// one address, or a list where an entry may map ports as ip:public:local
		$advertised = $settings['advertised-address'] ?? [];
		$advertised = is_string($advertised) ? [$advertised] : $advertised;
		if(!is_array($advertised) || !array_is_list($advertised) || count($advertised) > 8){ throw new \InvalidArgumentException('NetherNet advertised-address must be an address or a list of at most 8 addresses'); }
		foreach($advertised as $entry){
			if(!is_string($entry)){ throw new \InvalidArgumentException('NetherNet advertised-address must be a numeric IPv4 or IPv6 address, optionally as ip:public-port:local-port'); }
			$mapped = ExtRtcPeer::parseAdvertisedAddress($entry)['localPort'];
			// a local port outside the ice range would advertise nothing
			if($mapped !== null && ($mapped < $range[0] || $mapped > $range[1])){ throw new \InvalidArgumentException('NetherNet advertised-address local port ' . $mapped . ' is outside ice-port-range'); }
		}
		$settings['advertised-address'] = $advertised;
		$stun = $settings['stun-server'] ?? null;
		if($stun === ''){ $stun = null; }
		if($stun !== null){
			if(!is_string($stun)){ throw new \InvalidArgumentException('NetherNet stun-server must be host or host:port'); }
			ExtRtcPeer::parseStunServer($stun);
		}
		$settings['stun-server'] = $stun;
		$proxy = $settings['proxy-protocol'] ?? false;
		if(!is_bool($proxy)){ throw new \InvalidArgumentException('NetherNet proxy-protocol must be a boolean'); }
		$proxies = $settings['trusted-proxies'] ?? [];
		if(!is_array($proxies) || !array_is_list($proxies) || count($proxies) > 64 || array_filter($proxies, is_string(...)) !== $proxies){
			throw new \InvalidArgumentException('NetherNet trusted-proxies must be a list of at most 64 addresses or CIDR networks');
		}
		ProxyProtocol::assertNetworks($proxies);
		// a header from anyone would let players pick their own address
		if($proxy && $proxies === []){ throw new \InvalidArgumentException('NetherNet proxy-protocol needs trusted-proxies'); }
		$settings['trusted-proxies'] = $proxy ? $proxies : [];
		foreach(['tls-cert-file', 'tls-key-file'] as $name){
			if(($settings[$name] ?? '') === ''){ unset($settings[$name]); }
			elseif(!is_string($settings[$name]) || strlen($settings[$name]) > 1024){ throw new \InvalidArgumentException('NetherNet ' . $name . ' must be a local path'); }
		}
		if(isset($settings['tls-cert-file']) !== isset($settings['tls-key-file'])){ throw new \InvalidArgumentException('NetherNet tls-cert-file and tls-key-file must be set together'); }
		$tlsRequired = $settings['tls-required'] ?? false;
		if(!is_bool($tlsRequired)){ throw new \InvalidArgumentException('NetherNet tls-required must be a boolean'); }
		if($tlsRequired && !isset($settings['tls-cert-file'])){ throw new \InvalidArgumentException('NetherNet tls-required needs tls-cert-file and tls-key-file'); }
		$settings['tls-required'] = $tlsRequired;
		foreach(['max-connections' => [128, 1024], 'max-per-ip' => [4, 1024], 'max-http-connections' => [64, 1024], 'max-http-connections-per-ip' => [4, 1024], 'max-pending-negotiations' => [32, 1024], 'http-header-timeout' => [5, 60], 'signaling-timeout' => [15, 120], 'connect-timeout' => [15, 120], 'max-receive-queue-messages' => [4096, 65536]] as $name => [$default, $maximum]){
			$value = $settings[$name] ?? $default;
			if(!is_int($value) || $value < 1 || $value > $maximum){ throw new \InvalidArgumentException('NetherNet ' . $name . ' is outside its bounded integer range'); }
			$settings[$name] = $value;
		}
		if($settings['max-per-ip'] > $settings['max-connections'] || $settings['max-pending-negotiations'] > $settings['max-connections']){
			throw new \InvalidArgumentException('NetherNet per-IP and pending limits cannot exceed the connection limit');
		}
		if(isset($settings['server-token-claims']) && !is_array($settings['server-token-claims'])){ throw new \InvalidArgumentException('NetherNet server-token-claims must be a map'); }
		// ext-rtc is the default, ext-webrtc stays selectable for A/B checks
		$backend = getenv('AMBER_NETHERNET_BACKEND');
		$settings['backend'] = $backend === false || $backend === '' ? 'ext-rtc' : $backend;
		if(!in_array($settings['backend'], ['ext-webrtc', 'ext-rtc'], true)){ throw new \InvalidArgumentException('AMBER_NETHERNET_BACKEND must be ext-webrtc or ext-rtc'); }
		if(($settings['advertised-address'] !== [] || $settings['stun-server'] !== null) && $settings['backend'] !== 'ext-rtc'){ throw new \InvalidArgumentException('NetherNet advertised-address and stun-server need the ext-rtc backend'); }
		return new self($settings, $dataPath);
	}

	public function getBackendName() : string{ return $this->settings['backend']; }
	public function assertBackendAvailable() : void{
		// both link libdatachannel 0.24, one process must load only one of them
		if(extension_loaded('rtc') && extension_loaded('webrtc')){ throw new \RuntimeException('ext-rtc and ext-webrtc must not be loaded in the same PHP process'); }
		$this->settings['backend'] === 'ext-rtc' ? ExtRtcPeer::assertAvailable() : ExtWebRtcPeer::assertAvailable();
	}

	public function getBind() : string{ return $this->settings['bind']; }
	public function getMaxPerIp() : int{ return $this->settings['max-per-ip']; }
	public function describeUdp() : string{
		[$begin, $end] = $this->settings['ice-port-range'];
		return $begin === $end ? (string) $begin : $begin . '-' . $end;
	}
	public function getAdvertisedAddress() : ?string{ return $this->settings['advertised-address'][0] ?? null; }
	/** @return list<string> */
	public function getAdvertisedAddresses() : array{ return $this->settings['advertised-address']; }
	public function getStunServer() : ?string{ return $this->settings['stun-server']; }
	/** @return list<string> */
	public function getTrustedProxies() : array{ return $this->settings['trusted-proxies']; }
	/** @throws \InvalidArgumentException */
	public function createTlsConfig() : ?TlsConfig{
		if(!isset($this->settings['tls-cert-file'])){ return null; }
		return new TlsConfig(Path::makeAbsolute($this->settings['tls-cert-file'], $this->dataPath), Path::makeAbsolute($this->settings['tls-key-file'], $this->dataPath), $this->settings['tls-required']);
	}
	public function createPeer() : WebRtcPeer{
		[$begin, $end] = $this->settings['ice-port-range'];
		if($this->settings['backend'] === 'ext-rtc'){
			return new ExtRtcPeer($this->createTransportConfig(), $begin, $end, $this->settings['ice-bind-address'], $this->settings['ice-udp-mux'], $this->settings['advertised-address'], $this->settings['stun-server']);
		}
		return new ExtWebRtcPeer($this->createTransportConfig(), $begin, $end, $this->settings['ice-bind-address'], $this->settings['ice-udp-mux']);
	}
	public function createTransportConfig() : TransportConfig{
		return new TransportConfig(
			maxConnections: $this->settings['max-connections'], maxPendingNegotiations: $this->settings['max-pending-negotiations'],
			maxHttpConnections: $this->settings['max-http-connections'], maxHttpConnectionsPerIp: $this->settings['max-http-connections-per-ip'],
			httpHeaderTimeoutSeconds: $this->settings['http-header-timeout'], signalingTimeoutSeconds: $this->settings['signaling-timeout'], connectTimeoutSeconds: $this->settings['connect-timeout'],
			// clients send about 20 messages a second so 256 lasted under 13 seconds of a stalled main thread
			maxReceiveQueueMessages: $this->settings['max-receive-queue-messages'],
			// a playing client needs a frame each way per tick, chunk sending adds a few more
			globalPollMessages: max(self::POLL_MESSAGES_FLOOR, $this->settings['max-connections'] * self::POLL_MESSAGES_PER_CONNECTION),
			globalPollBytes: max(self::POLL_BYTES_FLOOR, $this->settings['max-connections'] * self::POLL_BYTES_PER_CONNECTION)
		);
	}

	private function readPem(string $file) : string{
		if(str_contains($file, "\0") || preg_match('~^[a-zA-Z][a-zA-Z0-9+.-]*://~', $file)){
			throw new \InvalidArgumentException('NetherNet keys must be local regular files');
		}
		$path = Path::makeAbsolute($file, $this->dataPath);
		if(!is_file($path) || !is_readable($path)){ throw new \InvalidArgumentException('NetherNet key file is unavailable'); }
		$pem = @file_get_contents($path, false, null, 0, 16385);
		if($pem === false || strlen($pem) > 16384 || !str_starts_with($pem, '-----BEGIN ')){
			throw new \InvalidArgumentException('NetherNet key file must contain at most 16384 bytes of PEM');
		}
		return $pem;
	}

	public function createIdentityHandler(?AuthKeyProvider $provider = null) : IdentityHandler{
		$server = $this->createServerIdentity();
		if($provider !== null){ return new MinecraftIdentityHandler($provider, $server, $this->createTransportConfig()); }
		// pinned trust supports offline setups
		if($this->settings['trusted-key-files'] === [] || !is_string($this->settings['issuer'] ?? null) || !is_string($this->settings['audience'] ?? null)){
			throw new \InvalidArgumentException('NetherNet requires the Minecraft authentication key provider');
		}
		$keys = [];
		foreach($this->settings['trusted-key-files'] as $kid => $file){
			$key = @openssl_pkey_get_public($this->readPem($file));
			$details = $key !== false ? openssl_pkey_get_details($key) : false;
			if($key === false || $details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048){
				throw new \InvalidArgumentException('NetherNet issuer keys must be RSA public keys of at least 2048 bits');
			}
			$keys[$kid] = $key;
		}
		$verifier = new ClientIdentityVerifier(static fn(?string $kid) => $kid !== null ? ($keys[$kid] ?? null) : array_values($keys), $this->settings['issuer'], $this->settings['audience'], MinecraftIdentityHandler::CLOCK_DRIFT_MAX);
		return new ClientServerIdentityHandler($verifier, $server, $this->createTransportConfig());
	}

	public function createServerIdentity() : ServerIdentity{
		$file = $this->settings['private-key-file'] ?? null;
		if($file !== null){
			if(!is_string($file) || $file === ''){ throw new \InvalidArgumentException('NetherNet private-key-file must be a local path'); }
			return new ServerIdentity($this->readPem($file), $this->settings['operator-domain'], claims: $this->settings['server-token-claims'] ?? []);
		}
		$path = Path::makeAbsolute('nethernet.key', $this->dataPath);
		$lock = @fopen($path . '.lock', 'c');
		if($lock === false){ throw new \RuntimeException('Cannot lock nethernet.key; check data directory permissions'); }
		$temporary = null;
		try{
			if(!flock($lock, LOCK_EX)){ throw new \RuntimeException('Cannot lock nethernet.key'); }
			if(is_link($path)){ throw new \InvalidArgumentException('Existing nethernet.key must not be a symbolic link'); }
			if(!file_exists($path)){
				// generating and exporting a key needs an openssl config file
				// linux runtime ships none
				$opensslConfig = tempnam(dirname($path), '.nethernet-openssl-');
				if($opensslConfig === false || file_put_contents($opensslConfig, "[req]\ndefault_bits = 2048\ndistinguished_name = dn\n[dn]\n") === false){
					throw new \RuntimeException('Cannot prepare NetherNet identity generation; check data directory permissions');
				}
				try{
					$options = ['config' => $opensslConfig];
					while(openssl_error_string() !== false); // report only this gen errors
					$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1'] + $options);
					if($key === false || !openssl_pkey_export($key, $pem, null, $options)){
						$errors = [];
						while(($error = openssl_error_string()) !== false){ $errors[] = $error; }
						throw new \RuntimeException('Cannot generate NetherNet P-384 identity' . ($errors !== [] ? ': ' . implode('; ', $errors) : ''));
					}
				}finally{
					@unlink($opensslConfig);
				}
				$temporary = tempnam(dirname($path), '.nethernet-key-');
				if($temporary === false){
					throw new \RuntimeException('Cannot restrict nethernet.key permissions');
				}
				self::restrictIdentityPermissions($temporary);
				if(file_put_contents($temporary, $pem) !== strlen($pem) || !rename($temporary, $path)){
					throw new \RuntimeException('Cannot securely save nethernet.key; check data directory permissions');
				}
				$temporary = null;
			}
			self::restrictIdentityPermissions($path);
			try{ return new ServerIdentity($this->readPem('nethernet.key'), $this->settings['operator-domain'], claims: $this->settings['server-token-claims'] ?? []); }
			catch(\InvalidArgumentException $e){ throw new \InvalidArgumentException('Existing nethernet.key is invalid; restore the server identity from backup', 0, $e); }
		}finally{
			if(is_string($temporary)){ @unlink($temporary); }
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	private static function restrictIdentityPermissions(string $path) : void{
		if(PHP_OS_FAMILY !== 'Windows'){
			if(!chmod($path, 0600)){ throw new \RuntimeException('Cannot restrict nethernet.key permissions'); }
			clearstatcache(true, $path);
			if((fileperms($path) & 0777) !== 0600){
				throw new \RuntimeException('The data directory filesystem cannot restrict nethernet.key to its owner; use a filesystem supporting private file permissions');
			}
			return;
		}
		// windows chmod does not set access rights
		$script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
try{
    $path=$env:AMBER_NETHERNET_KEY_PATH
    $sid=[System.Security.Principal.WindowsIdentity]::GetCurrent().User
    $acl=New-Object System.Security.AccessControl.FileSecurity
    $acl.SetOwner($sid)
    $acl.SetAccessRuleProtection($true,$false)
    $rule=New-Object System.Security.AccessControl.FileSystemAccessRule($sid,'FullControl','Allow')
    $acl.AddAccessRule($rule)
    [System.IO.File]::SetAccessControl($path,$acl)
    $actual=[System.IO.File]::GetAccessControl($path)
    $rules=$actual.GetAccessRules($true,$true,[System.Security.Principal.SecurityIdentifier])
    if(!$actual.AreAccessRulesProtected -or $rules.Count -ne 1 -or $rules[0].IdentityReference.Value -ne $sid.Value -or $rules[0].AccessControlType -ne 'Allow'){exit 1}
}catch{exit 1}
POWERSHELL;
		$executable = getenv('SystemRoot') . '/System32/WindowsPowerShell/v1.0/powershell.exe';
		$process = proc_open([$executable, '-NoProfile', '-NonInteractive', '-EncodedCommand', base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'))], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, env_vars: array_merge(getenv(), ['AMBER_NETHERNET_KEY_PATH' => $path]));
		if($process === false){ throw new \RuntimeException('Cannot establish private Windows permissions for nethernet.key'); }
		fclose($pipes[0]);
		stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		stream_get_contents($pipes[2]);
		fclose($pipes[2]);
		if(proc_close($process) !== 0){ throw new \RuntimeException('Cannot establish private Windows permissions for nethernet.key'); }
	}
}
