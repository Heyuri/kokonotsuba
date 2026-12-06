<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\database\baseRepository;

/**
 * Repositories cannot issue SQL text.
 *
 * Every statement is built with the query builder ($this->from()). baseRepository holds the
 * connection privately and offers no method that takes a statement, and no repository source
 * calls a raw query*() helper or reaches for the connection.
 */
final class NoRawSqlTest extends TestCase {
	/** Parameter names that would carry a statement. */
	private const SQL_PARAMETER_NAMES = ['sql', 'query', 'statement', 'rawSql'];

	public function testNoRepositoryCallsARawQueryHelper(): void {
		$this->assertSame([], $this->repositoriesMatching('/\$this->query[A-Za-z]*\(/'), 'use $this->from() instead of raw query*() calls');
	}

	public function testNoRepositoryTouchesTheConnection(): void {
		$this->assertSame([], $this->repositoriesMatching('/\$this->databaseConnection\b/'), 'repositories reach the database only through the builder');
	}

	public function testNoRepositoryReadsTheNextAutoIncrement(): void {
		// the insert hands the id back; asking the table first races other inserts
		$this->assertSame([], $this->repositoriesMatching('/getNextAutoIncrement\s*\(/'), 'take the id from the insert, never read it off the table first');
	}

	public function testTheConnectionIsPrivateToBaseRepository(): void {
		$property = new \ReflectionProperty(baseRepository::class, 'databaseConnection');

		$this->assertTrue($property->isPrivate(), 'baseRepository::$databaseConnection must stay private');
	}

	public function testBaseRepositoryOffersNoMethodTakingSqlText(): void {
		$this->assertSame([], $this->sqlTakingMethods(), 'baseRepository must not expose a method that takes a statement');
	}

	/**
	 * Non-private baseRepository methods that are raw query helpers or take a string named like SQL.
	 *
	 * @return string[] Method names.
	 */
	private function sqlTakingMethods(): array {
		$offenders = [];
		$methods = (new \ReflectionClass(baseRepository::class))->getMethods();

		// every method a subclass can call
		foreach ($methods as $method) {
			if (!$method->isPrivate() && $this->takesSql($method)) {
				$offenders[] = $method->getName();
			}
		}

		return $offenders;
	}

	/**
	 * Whether a method looks like a raw SQL entry point.
	 *
	 * @param \ReflectionMethod $method Method.
	 * @return bool
	 */
	private function takesSql(\ReflectionMethod $method): bool {
		// the old helper family by name
		if (preg_match('/^query[A-Z]?/', $method->getName())) {
			return true;
		}

		// any string parameter named like a statement
		foreach ($method->getParameters() as $parameter) {
			if ($this->isSqlParameter($parameter)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a parameter is a string named like a statement.
	 *
	 * @param \ReflectionParameter $parameter Parameter.
	 * @return bool
	 */
	private function isSqlParameter(\ReflectionParameter $parameter): bool {
		$type = (string)$parameter->getType();

		return str_contains($type, 'string') && in_array($parameter->getName(), self::SQL_PARAMETER_NAMES, true);
	}

	/**
	 * Repository files whose source matches a pattern.
	 *
	 * @param string $pattern Regex.
	 * @return string[] Paths relative to the repo root.
	 */
	private function repositoriesMatching(string $pattern): array {
		$matches = [];

		// scan every repository source
		foreach ($this->repositoryFiles() as $file) {
			if (preg_match($pattern, (string)file_get_contents($file))) {
				$matches[] = substr($file, strlen(KOKO_TEST_ROOT) + 1);
			}
		}

		return $matches;
	}

	/**
	 * Every PHP file under code/ and module/ declaring a class that extends baseRepository.
	 *
	 * @return string[]
	 */
	private function repositoryFiles(): array {
		$files = [];
		$roots = [KOKO_TEST_ROOT . '/code', KOKO_TEST_ROOT . '/module'];

		// walk both trees
		foreach ($roots as $root) {
			$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
			foreach ($iterator as $file) {
				if ($this->isRepositoryFile($file)) {
					$files[] = $file->getPathname();
				}
			}
		}

		return $files;
	}

	/**
	 * Whether a file is a PHP repository source.
	 *
	 * @param \SplFileInfo $file File.
	 * @return bool
	 */
	private function isRepositoryFile(\SplFileInfo $file): bool {
		return $file->getExtension() === 'php' && str_contains((string)file_get_contents($file->getPathname()), 'extends baseRepository');
	}
}
