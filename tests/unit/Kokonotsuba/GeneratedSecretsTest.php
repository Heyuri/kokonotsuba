<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\config\generatedSecrets;

/** generatedSecrets: public default seeds are replaced once, and the replacement sticks. */
class GeneratedSecretsTest extends TestCase {

	/** A fresh secrets path in its own temp directory. */
	private function freshPath(): string {
		$dir = sys_get_temp_dir() . '/koko_secrets_' . bin2hex(random_bytes(4));
		mkdir($dir);

		return $dir . '/generatedSecrets.php';
	}

	public function testDefaultsAreReplacedAndPersisted(): void {
		$path = $this->freshPath();
		generatedSecrets::forget();

		$config = generatedSecrets::fill(['IDSEED' => 'setrandom', 'TRIPSALT' => '', 'OTHER' => 1], $path);

		$this->assertSame(64, strlen($config['IDSEED']));
		$this->assertSame(64, strlen($config['TRIPSALT']));
		$this->assertFalse($config['IDSEED'] === $config['TRIPSALT']);
		$this->assertSame(1, $config['OTHER']);
		$this->assertTrue(is_file($path));

		// a later request, with nothing cached, reads the same values back
		generatedSecrets::forget();
		$again = generatedSecrets::fill(['IDSEED' => 'setrandom', 'TRIPSALT' => ''], $path);

		$this->assertSame($config['IDSEED'], $again['IDSEED']);
		$this->assertSame($config['TRIPSALT'], $again['TRIPSALT']);
	}

	public function testConfiguredSecretsAreLeftAlone(): void {
		$path = $this->freshPath();
		generatedSecrets::forget();

		$config = generatedSecrets::fill(['IDSEED' => 'mine', 'TRIPSALT' => 'salt'], $path);

		$this->assertSame('mine', $config['IDSEED']);
		$this->assertSame('salt', $config['TRIPSALT']);
		$this->assertFalse(is_file($path));
	}

	public function testOnlyThePlaceholderKeyIsFilled(): void {
		$path = $this->freshPath();
		generatedSecrets::forget();

		$config = generatedSecrets::fill(['IDSEED' => 'mine', 'TRIPSALT' => ''], $path);

		$this->assertSame('mine', $config['IDSEED']);
		$this->assertSame(64, strlen($config['TRIPSALT']));
	}

	public function testThePersistedFilePrintsNothing(): void {
		$path = $this->freshPath();
		generatedSecrets::forget();
		generatedSecrets::fill(['IDSEED' => '', 'TRIPSALT' => ''], $path);

		ob_start();
		include $path;
		$this->assertSame('', ob_get_clean());
	}
}
