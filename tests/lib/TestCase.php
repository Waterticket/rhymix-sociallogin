<?php

namespace Rhymix\Modules\Sociallogin\Tests\Lib;

abstract class TestCase
{
	public function setUp(): void
	{
		Fixture::reset();
	}

	public function tearDown(): void
	{
		// 코어의 HTTP 클래스는 예외를 삼키므로, 등록하지 않은 주소로 보낸 요청이 있었는지 여기서 확인한다.
		$this->same([], MockHttp::$unexpected, '예상하지 못한 외부 요청');
	}

	protected function same($expected, $actual, string $message = '값이 같아야 합니다'): void
	{
		Runner::check($expected === $actual, $message . "\n      기대: " . var_export($expected, true) . "\n      실제: " . var_export($actual, true));
	}

	protected function ok($value, string $message): void
	{
		Runner::check((bool)$value, $message);
	}

	/** 호출이 거부되는지 확인하고 오류 문구를 돌려준다. PHP 자체 오류(TypeError 등)는 거부로 인정하지 않는다. */
	protected function rejects(callable $callback, ?string $message_key = null, string $label = ''): string
	{
		$message = null;
		try
		{
			$output = $callback();
			if ($output instanceof \BaseObject && !$output->toBool())
			{
				$message = $output->getMessage();
			}
		}
		catch (\Rhymix\Framework\Exception $e)
		{
			$message = $e->getMessage();
		}

		Runner::check($message !== null, trim($label . ' 거부되어야 합니다'));
		if ($message !== null && $message_key !== null)
		{
			$this->same(self::text($message_key), self::text($message), trim($label . ' 오류 문구'));
		}
		return strval($message);
	}

	/** 드라이버가 돌려준 오류에 인증 기록용 결과와 오류 코드가 있는지 확인한다. */
	protected function failsWith(string $result, string $error_code, callable $callback, string $label = ''): void
	{
		$output = $callback();
		$this->same([false, $result, $error_code], [$output->toBool(), $output->get('log_result'), $output->get('log_error_code')], trim($label . ' 결과와 오류 코드'));
	}

	/** 언어 키와 이미 번역된 문구를 같은 형태로 바꾼다. */
	protected static function text(string $message): string
	{
		$text = lang($message);
		return $text !== $message || str_contains($message, '.') || str_contains($message, ' ') ? strval($text) : strval(lang('sociallogin.' . $message));
	}

	/** 모듈이 남긴 오류 기록에 특정 문구가 있는지 확인한다. */
	protected function logged(string $needle, string $message = ''): void
	{
		$logs = Runner::takeLogs();
		Runner::check(str_contains(implode("\n", $logs), $needle), ($message ?: '오류 기록') . ": '{$needle}' 가 있어야 합니다 — 실제: " . implode(' | ', $logs));
	}

	/** protected 메서드를 직접 확인할 때 사용한다. */
	protected static function invoke($target, string $method, ...$args)
	{
		return (new \ReflectionMethod($target, $method))->invoke(is_object($target) ? $target : null, ...$args);
	}
}
