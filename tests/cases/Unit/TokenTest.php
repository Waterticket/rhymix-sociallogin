<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Unit;

use Rhymix\Modules\Sociallogin\Models\Token;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * DB에 저장하는 SNS 토큰의 암호화
 */
class TokenTest extends TestCase
{
	public function testRoundTrip(): void
	{
		foreach (['token', str_repeat('긴 토큰', 500), 'enc:처럼 보이는 토큰', "\0\xff"] as $token)
		{
			$encrypted = Token::encrypt($token);
			$this->ok(str_starts_with($encrypted, 'enc:rhymix:') && !str_contains($encrypted, $token), '원래 값이 보이지 않아야 한다');
			$this->same($token, Token::decrypt($encrypted));
		}
		$this->ok(Token::encrypt('token') !== Token::encrypt('token'), '같은 토큰도 매번 다르게 암호화한다');
		$this->same('', Token::encrypt(''));
	}

	public function testPlainTokenFromOldVersion(): void
	{
		$this->same('ya29.old', Token::decrypt('ya29.old'));
		$this->same('', Token::decrypt(''));
	}

	/** 암호문을 그대로 SNS에 보내거나 예외로 탈퇴가 중단되면 안 된다. */
	public function testBrokenTokenBecomesEmpty(): void
	{
		$encrypted = Token::encrypt('token');
		foreach (['잘린 값' => substr($encrypted, 0, -10), '변조' => substr_replace($encrypted, $encrypted[40] === 'A' ? 'B' : 'A', 40, 1), '빈 값' => 'enc:rhymix:', '모르는 방식' => 'enc:v9:abc'] as $label => $value)
		{
			$this->same('', Token::decrypt($value), $label);
			$this->logged('could not be decrypted', $label);
		}
	}
}
