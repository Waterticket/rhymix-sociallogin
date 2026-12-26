<?php

namespace Rhymix\Modules\Sociallogin\Tests\Lib;

/**
 * 별도 도구 없이 PHP CLI만으로 실행하는 테스트 러너
 *
 * 단언이 실패해도 중단하지 않고 모아서 보고한다. 모듈 코드에서 발생한 PHP 경고와 사용 중단 알림도 실패로 처리한다.
 */
class Runner
{
	protected static array $_results = [];
	protected static array $_failures = [];
	protected static array $_logs = [];
	protected static array $_known = [];
	protected static array $_known_found = [];
	protected static string $_current = '';
	protected static int $_assertions = 0;

	public static function run(string $case_dir, string $filter = ''): int
	{
		$files = array_filter(glob($case_dir . '/*/*Test.php'), function ($file) use ($filter) {
			return $filter === '' || stripos(basename(dirname($file)) . '/' . basename($file), $filter) !== false;
		});

		self::$_known = require dirname($case_dir) . '/known_issues.php';
		error_reporting(E_ALL);
		set_error_handler([self::class, 'handleError']);

		$start = microtime(true);
		foreach ($files as $file)
		{
			require_once $file;
			$class = 'Rhymix\\Modules\\Sociallogin\\Tests\\Cases\\' . basename(dirname($file)) . '\\' . basename($file, '.php');
			$instance = new $class();
			echo str_pad(basename(dirname($file)) . '/' . basename($file, '.php'), 36);
			foreach (get_class_methods($instance) as $method)
			{
				if (str_starts_with($method, 'test'))
				{
					self::_runMethod($instance, $method);
				}
			}
			echo "\n";
		}

		// 고쳐진 문제가 목록에 남아 있으면 같은 문제가 다시 생겨도 알 수 없으므로, 전체를 실행했을 때 확인한다.
		foreach ($filter === '' ? array_diff_key(self::$_known, self::$_known_found) : [] as [$where, $needle])
		{
			self::$_results[] = false;
			self::$_failures[] = [$where, "더 이상 발생하지 않는 문제입니다. known_issues.php에서 지우세요: {$needle}"];
		}

		return self::_report(microtime(true) - $start);
	}

	protected static function _runMethod(TestCase $instance, string $method): void
	{
		self::$_current = basename(str_replace('\\', '/', get_class($instance))) . '::' . $method;
		self::$_logs = [];
		$before = count(self::$_failures);
		foreach (['setUp', $method, 'tearDown'] as $step)
		{
			try
			{
				$instance->$step();
			}
			catch (\Throwable $e)
			{
				self::fail(get_class($e) . ': ' . $e->getMessage() . ' @ ' . str_replace(\RX_BASEDIR, '', $e->getFile()) . ':' . $e->getLine());
			}
		}

		// 테스트가 확인하지 않은 오류 기록이 남아 있으면 예상하지 못한 실패로 본다.
		foreach (self::$_logs as $message)
		{
			self::fail('확인하지 않은 오류 기록: ' . $message);
		}

		$ok = count(self::$_failures) === $before;
		self::$_results[] = $ok;
		echo $ok ? '.' : 'F';
	}

	/** 모듈이 trigger_error()로 남긴 기록은 모아 두고, 모듈 코드에서 난 PHP 경고는 실패로 처리한다. */
	public static function handleError(int $level, string $message, string $file, int $line): bool
	{
		if (!str_contains($file, '/modules/sociallogin/') || str_contains($file, '/modules/sociallogin/vendor/') || !(error_reporting() & $level))
		{
			return true;
		}
		if ($level === E_USER_WARNING)
		{
			self::$_logs[] = $message;
			return true;
		}
		self::fail('PHP 경고: ' . $message . ' @ ' . str_replace(\RX_BASEDIR, '', $file) . ':' . $line);
		return true;
	}

	/** 지금까지 모듈이 남긴 오류 기록을 꺼낸다. */
	public static function takeLogs(): array
	{
		$logs = self::$_logs;
		self::$_logs = [];
		return $logs;
	}

	protected static function _report(float $elapsed): int
	{
		// 케이스를 하나도 찾지 못한 것은 통과가 아니다.
		if (!self::$_results)
		{
			echo "\n테스트를 하나도 찾지 못했습니다.\n";
			return 1;
		}

		$failed = count(array_filter(self::$_results, fn($ok) => !$ok));
		echo "\n";
		foreach (self::$_failures as [$where, $message])
		{
			echo "✗ {$where}\n    {$message}\n\n";
		}
		if (self::$_known_found)
		{
			echo '⚠ 고치지 않은 알려진 문제 ' . count(self::$_known_found) . "건 (tests/known_issues.php)\n";
		}
		printf("테스트 %d개 · 단언 %d개 · %.1f초 — %s\n", count(self::$_results), self::$_assertions, $elapsed, $failed ? "실패 {$failed}건" : '전부 통과');
		return $failed ? 1 : 0;
	}

	public static function fail(string $message): void
	{
		foreach (self::$_known as $index => [$where, $needle])
		{
			if (str_contains($message, $needle) && ($where === self::$_current || str_contains($message, '@ modules/sociallogin/' . $where . ':')))
			{
				self::$_known_found[$index] = true;
				return;
			}
		}
		// 반복문 안에서 같은 문제가 여러 번 나오면 한 번만 보고한다.
		if (in_array([self::$_current, $message], self::$_failures, true))
		{
			return;
		}
		self::$_failures[] = [self::$_current, $message];
	}

	public static function check(bool $ok, string $message): void
	{
		self::$_assertions++;
		if (!$ok)
		{
			self::fail($message);
		}
	}
}
