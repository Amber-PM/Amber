<?php
declare(strict_types=1);

namespace pocketmine\network\mcpe\nethernet;

require_once dirname(__DIR__, 3) . '/nethernet-bootstrap.php';

use PHPUnit\Framework\TestCase;

final class NetherNetConfigTest extends TestCase{
	public static function setUpBeforeClass() : void{
		if(!class_exists(\amber\nethernet\Transport::class)){ self::fail('Required NetherNet package is unavailable; run composer install'); }
	}

	public function testDisabledConfigurationDoesNotReadKeysOrRequireNativeBackend() : void{
		self::assertNull(NetherNetConfig::fromArray(['enabled' => false, 'private-key-file' => 'missing', 'trusted-key-files' => 'invalid'], sys_get_temp_dir()));
	}

	public function testAbsentEnableFlagUsesPocketMineDefaults() : void{
		self::assertSame('tcp://0.0.0.0:19132', NetherNetConfig::fromArray([], sys_get_temp_dir())->getBind());
	}

	public function testServerPortZeroLetsTheSystemPickTheSignalingPort() : void{
		self::assertSame('tcp://0.0.0.0:0', NetherNetConfig::fromArray([], sys_get_temp_dir(), 0)?->getBind());
		$this->expectException(\InvalidArgumentException::class);
		NetherNetConfig::fromArray(['signaling-port' => -1], sys_get_temp_dir());
	}

	public function testStringFalseCannotAccidentallyEnableTransport() : void{
		$this->expectException(\InvalidArgumentException::class);
		NetherNetConfig::fromArray(['enabled' => 'false'], sys_get_temp_dir());
	}

	public function testMissingTrustFailsBeforeListening() : void{
		$this->expectException(\InvalidArgumentException::class);
		NetherNetConfig::fromArray(['enabled' => true, 'private-key-file' => 'missing-identity.pem'], sys_get_temp_dir())->createIdentityHandler();
	}

	public function testEnvironmentSetsOnePortMuxAndPublicAddress() : void{
		$previous = [getenv('AMBER_NETHERNET_PORT'), getenv('AMBER_NETHERNET_PUBLIC_IP')];
		try{
			putenv('AMBER_NETHERNET_PORT=25058');
			putenv('AMBER_NETHERNET_PUBLIC_IP=203.0.113.7');
			$config = NetherNetConfig::fromArray(['ice-port-range' => [20000, 20127], 'ice-bind-address' => '127.0.0.1'], sys_get_temp_dir()) ?? self::fail('NetherNet disabled');
			self::assertSame('25058', $config->describeUdp());
			self::assertSame('203.0.113.7', $config->getAdvertisedAddress());
			putenv('AMBER_NETHERNET_PORT=');
			putenv('AMBER_NETHERNET_PUBLIC_IP=');
			$config = NetherNetConfig::fromArray([], sys_get_temp_dir()) ?? self::fail('NetherNet disabled');
			self::assertSame('20000-20127', $config->describeUdp());
			self::assertNull($config->getAdvertisedAddress());
			foreach(['0', '65536', '25058 ', 'abc'] as $invalid){
				putenv('AMBER_NETHERNET_PORT=' . $invalid);
				try{
					NetherNetConfig::fromArray([], sys_get_temp_dir());
					self::fail('Invalid AMBER_NETHERNET_PORT accepted: ' . $invalid);
				}catch(\InvalidArgumentException){}
			}
			putenv('AMBER_NETHERNET_PORT');
			putenv('AMBER_NETHERNET_PUBLIC_IP=0.0.0.0');
			$this->expectException(\InvalidArgumentException::class);
			NetherNetConfig::fromArray([], sys_get_temp_dir());
		}finally{
			putenv($previous[0] === false ? 'AMBER_NETHERNET_PORT' : 'AMBER_NETHERNET_PORT=' . $previous[0]);
			putenv($previous[1] === false ? 'AMBER_NETHERNET_PUBLIC_IP' : 'AMBER_NETHERNET_PUBLIC_IP=' . $previous[1]);
		}
	}

	public function testBackendDefaultsToExtRtcAndAcceptsOnlyKnownOptIn() : void{
		$previous = getenv('AMBER_NETHERNET_BACKEND');
		try{
			putenv('AMBER_NETHERNET_BACKEND');
			self::assertSame('ext-rtc', NetherNetConfig::fromArray([], sys_get_temp_dir())?->getBackendName());
			putenv('AMBER_NETHERNET_BACKEND=');
			self::assertSame('ext-rtc', NetherNetConfig::fromArray([], sys_get_temp_dir())?->getBackendName());
			putenv('AMBER_NETHERNET_BACKEND=ext-webrtc');
			self::assertSame('ext-webrtc', NetherNetConfig::fromArray([], sys_get_temp_dir())?->getBackendName());
			putenv('AMBER_NETHERNET_BACKEND=webrtc');
			$this->expectException(\InvalidArgumentException::class);
			NetherNetConfig::fromArray([], sys_get_temp_dir());
		}finally{
			putenv($previous === false ? 'AMBER_NETHERNET_BACKEND' : 'AMBER_NETHERNET_BACKEND=' . $previous);
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function invalidMuxSettings() : iterable{
		yield 'not a boolean' => [['ice-udp-mux' => 'true']];
		yield 'port range' => [['ice-udp-mux' => true, 'ice-port-range' => [20000, 20001], 'ice-bind-address' => '127.0.0.1']];
	}

	/** @param array<string, mixed> $settings */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalidMuxSettings')]
	public function testUnsafeMuxSettingsFailAtStartup(array $settings) : void{
		$this->expectException(\InvalidArgumentException::class);
		NetherNetConfig::fromArray($settings, sys_get_temp_dir());
	}

	public function testWindowsMuxRequiresExplicitIceBindAddress() : void{
		if(PHP_OS_FAMILY !== 'Windows'){
			self::assertNotNull(NetherNetConfig::fromArray(['ice-udp-mux' => true, 'ice-port-range' => [20000, 20000]], sys_get_temp_dir()));
			return;
		}
		self::assertNotNull(NetherNetConfig::fromArray(['ice-udp-mux' => true, 'ice-port-range' => [20000, 20000], 'ice-bind-address' => '127.0.0.1'], sys_get_temp_dir()));
		$this->expectException(\InvalidArgumentException::class);
		NetherNetConfig::fromArray(['ice-udp-mux' => true, 'ice-port-range' => [20000, 20000]], sys_get_temp_dir());
	}

	public function testInvalidLimitsFailClosed() : void{
		$this->expectException(\InvalidArgumentException::class);
		NetherNetConfig::fromArray($this->settings() + ['max-connections' => 0], sys_get_temp_dir());
	}

	/** @return array<string, mixed> */
	public function settings() : array{
		return ['enabled' => true, 'bind' => 'tcp://127.0.0.1:0', 'operator-domain' => 'test.invalid', 'private-key-file' => 'operator.pem', 'trusted-key-files' => ['issuer-key' => 'issuer.pem'], 'issuer' => 'test-issuer', 'audience' => 'test-audience'];
	}

	public function testMissingKeyFilesFailClosed() : void{
		$config = NetherNetConfig::fromArray($this->settings(), sys_get_temp_dir());
		self::assertNotNull($config);
		$this->expectException(\InvalidArgumentException::class);
		$config->createIdentityHandler();
	}

	public function testLoadedTrustRejectsMalformedTransportIdentity() : void{
		$directory = sys_get_temp_dir() . '/amber-nethernet-' . bin2hex(random_bytes(6));
		mkdir($directory);
		try{
			$operator = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'config' => __DIR__ . '/openssl.cnf']);
			$issuer = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'config' => __DIR__ . '/openssl.cnf']);
			self::assertNotFalse($operator);
			self::assertNotFalse($issuer);
			self::assertTrue(openssl_pkey_export($operator, $private, null, ['config' => __DIR__ . '/openssl.cnf']));
			file_put_contents($directory . '/operator.pem', $private);
			file_put_contents($directory . '/issuer.pem', openssl_pkey_get_details($issuer)['key']);
			$config = NetherNetConfig::fromArray($this->settings(), $directory);
			$handler = $config->createIdentityHandler();
			$failed = false;
			$handler->verifyClient('invalid', '{"fingerprint":[]}', 'invalid', static function($identity, $error) use (&$failed) : void{ $failed = $identity === null && $error !== null; });
			self::assertTrue($failed);
		}finally{
			foreach(['operator.pem', 'issuer.pem'] as $name){ if(is_file($directory . '/' . $name)){ unlink($directory . '/' . $name); } }
			rmdir($directory);
		}
	}

	public function testNewKeysDefaultToThePreviousBehaviour() : void{
		$config = NetherNetConfig::fromArray([], sys_get_temp_dir()) ?? self::fail('NetherNet disabled');
		self::assertSame([], $config->getAdvertisedAddresses());
		self::assertNull($config->getStunServer());
		self::assertSame([], $config->getTrustedProxies());
		self::assertNull($config->createTlsConfig());
		$limits = $config->createTransportConfig();
		$defaults = new \amber\nethernet\TransportConfig();
		foreach(['maxHttpConnectionsPerIp', 'httpHeaderTimeoutSeconds', 'signalingTimeoutSeconds', 'connectTimeoutSeconds', 'maxHttpConnections', 'maxConnections', 'maxPendingNegotiations'] as $name){
			self::assertSame($defaults->{$name}, $limits->{$name}, $name);
		}
		// raised on purpose, 256 dropped players after a 13 second stall
		self::assertSame(4096, $limits->maxReceiveQueueMessages);
	}

	public function testPollBudgetsHoldEveryConnectionAndStayBounded() : void{
		foreach([1 => [512, 8388608], 128 => [512, 8388608], 300 => [1200, 19660800], 1024 => [4096, 67108864]] as $connections => [$messages, $bytes]){
			$config = NetherNetConfig::fromArray(['max-connections' => $connections, 'max-per-ip' => 1, 'max-pending-negotiations' => 1], sys_get_temp_dir()) ?? self::fail('NetherNet disabled');
			$limits = $config->createTransportConfig();
			self::assertSame([$messages, $bytes], [$limits->globalPollMessages, $limits->globalPollBytes], "max-connections $connections");
			self::assertGreaterThanOrEqual(2 * $connections, $limits->globalPollMessages);
			// the per-peer cap is untouched
			self::assertSame((new \amber\nethernet\TransportConfig())->peerPollMessages, $limits->peerPollMessages);
		}
	}

	public function testAddressStunProxyAndLimitKeysAreApplied() : void{
		$config = NetherNetConfig::fromArray([
			'advertised-address' => ['203.0.113.7', '198.51.100.9:31000:20000'], 'stun-server' => 'stun.example.com:19302',
			'proxy-protocol' => true, 'trusted-proxies' => ['10.0.0.0/8', '::1'],
			'max-http-connections-per-ip' => 16, 'http-header-timeout' => 3, 'signaling-timeout' => 30, 'connect-timeout' => 20
		], sys_get_temp_dir()) ?? self::fail('NetherNet disabled');
		self::assertSame(['203.0.113.7', '198.51.100.9:31000:20000'], $config->getAdvertisedAddresses());
		self::assertSame('203.0.113.7', $config->getAdvertisedAddress());
		self::assertSame('stun.example.com:19302', $config->getStunServer());
		self::assertSame(['10.0.0.0/8', '::1'], $config->getTrustedProxies());
		$limits = $config->createTransportConfig();
		self::assertSame([16, 3, 30, 20], [$limits->maxHttpConnectionsPerIp, $limits->httpHeaderTimeoutSeconds, $limits->signalingTimeoutSeconds, $limits->connectTimeoutSeconds]);
		// the list is ignored while the switch is off
		$off = NetherNetConfig::fromArray(['trusted-proxies' => ['10.0.0.1']], sys_get_temp_dir()) ?? self::fail('NetherNet disabled');
		self::assertSame([], $off->getTrustedProxies());
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function invalidNewKeys() : iterable{
		yield 'proxy protocol without proxies' => [['proxy-protocol' => true]];
		yield 'proxy protocol not boolean' => [['proxy-protocol' => 'yes']];
		yield 'proxy hostname' => [['proxy-protocol' => true, 'trusted-proxies' => ['proxy.local']]];
		yield 'proxy bad prefix' => [['proxy-protocol' => true, 'trusted-proxies' => ['10.0.0.0/40']]];
		yield 'proxies not a list' => [['trusted-proxies' => '10.0.0.1']];
		yield 'advertised hostname' => [['advertised-address' => 'play.example.com']];
		yield 'advertised single port' => [['advertised-address' => ['203.0.113.7:31000']]];
		yield 'advertised non string' => [['advertised-address' => [5]]];
		yield 'advertised local port outside range' => [['advertised-address' => ['203.0.113.7:31000:19000']]];
		yield 'stun with spaces' => [['stun-server' => 'stun example']];
		yield 'stun bad port' => [['stun-server' => 'stun.example.com:0']];
		yield 'timeout zero' => [['signaling-timeout' => 0]];
		yield 'timeout too long' => [['connect-timeout' => 121]];
		yield 'per ip zero' => [['max-http-connections-per-ip' => 0]];
		yield 'tls certificate without key' => [['tls-cert-file' => 'cert.pem']];
		yield 'tls key without certificate' => [['tls-key-file' => 'key.pem']];
		yield 'tls required without files' => [['tls-required' => true]];
		yield 'tls required not boolean' => [['tls-required' => 'yes']];
		yield 'tls path not a string' => [['tls-cert-file' => 5, 'tls-key-file' => 'key.pem']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidNewKeys')]
	public function testInvalidNewKeysFailAtStartup(array $settings) : void{
		$this->expectException(\InvalidArgumentException::class);
		NetherNetConfig::fromArray($settings, sys_get_temp_dir());
	}

	public function testMissingTlsFilesFailWhenTheListenerIsCreated() : void{
		$config = NetherNetConfig::fromArray(['tls-cert-file' => 'missing-cert.pem', 'tls-key-file' => 'missing-key.pem'], sys_get_temp_dir()) ?? self::fail('NetherNet disabled');
		$this->expectException(\InvalidArgumentException::class);
		$config->createTlsConfig();
	}
}
