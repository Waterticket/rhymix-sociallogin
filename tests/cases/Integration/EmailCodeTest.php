<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Framework\DB;
use Rhymix\Modules\Sociallogin\Controllers\User;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * SNS가 인증을 보증하지 않는 이메일을 인증코드로 확인하는 과정
 */
class EmailCodeTest extends TestCase
{
	public function setUp(): void
	{
		parent::setUp();
		Fixture::memberConfig(['enable_confirm' => 'Y']);
		Fixture::config(['verify_unverified_email' => 'Y']);
		Fixture::google(['email' => 'unverified@test.invalid', 'email_verified' => false]);
	}

	protected function _send(string $email = 'me@test.invalid')
	{
		return Fixture::call('User', 'procSocialloginSendEmailCode', ['email_address' => $email]);
	}

	protected function _confirm(string $code)
	{
		return Fixture::call('User', 'procSocialloginConfirmEmailCode', ['code' => $code]);
	}

	protected function _signup(string $email = 'me@test.invalid')
	{
		return Fixture::call('User', 'procSocialloginMemberSignup', ['nick_name' => '새회원', 'email_address' => $email]);
	}

	public function testSignupWithVerifiedAddress(): void
	{
		$this->same(0, Fixture::memberCount(), '인증하기 전에는 가입되지 않는다');
		$this->rejects(fn() => $this->_signup(), 'msg_email_code_required');
		$this->_send();
		$this->rejects(fn() => $this->_signup(), 'msg_email_code_required', '코드를 확인하지 않음');

		$this->ok(preg_match('/^\d{6}$/', $_SESSION['sociallogin_email_code']['code']) === 1, '6자리 숫자');
		$response = $this->_confirm($_SESSION['sociallogin_email_code']['code']);
		$this->ok(!str_contains(json_encode($response->getVariables()), $_SESSION['sociallogin_email_code']['code']), '응답에 인증코드를 포함하지 않는다');
		$this->rejects(fn() => $this->_signup('victim@test.invalid'), 'msg_email_code_required', '인증한 주소와 다른 주소');
		$this->rejects(fn() => $this->_signup(''), 'msg_email_code_required', '빈 주소');
		$this->same(0, Fixture::memberCount());

		$this->_signup();
		$this->same([1, 1], [Fixture::count('member', "email_address = 'me@test.invalid' AND denied = 'N'"), Fixture::count('sociallogin')]);
		$this->ok(!isset($_SESSION['sociallogin_email_code']), '사용한 인증 상태를 지운다');
	}

	public function testAttemptLimit(): void
	{
		$this->_send();
		$code = $_SESSION['sociallogin_email_code']['code'];
		for ($i = 0; $i < User::EMAIL_CODE_MAX_ATTEMPTS; $i++)
		{
			$this->rejects(fn() => $this->_confirm('000000'), 'msg_email_code_incorrect');
		}
		$this->rejects(fn() => $this->_confirm($code), 'msg_email_code_expired', '횟수를 넘기면 맞는 코드도 거부한다');
	}

	public function testExpiry(): void
	{
		$this->rejects(fn() => $this->_confirm(''), 'msg_email_code_expired', '코드를 받지 않음');
		$this->_send();
		$_SESSION['sociallogin_email_code']['time'] = time() - User::EMAIL_CODE_LIFETIME - 1;
		$this->rejects(fn() => $this->_confirm($_SESSION['sociallogin_email_code']['code']), 'msg_email_code_expired');
	}

	public function testRateLimitAndNewAddress(): void
	{
		$this->_send();
		$this->_confirm($_SESSION['sociallogin_email_code']['code']);
		$this->rejects(fn() => $this->_send('other@test.invalid'), 'msg_email_code_rate_limited');

		DB::getInstance()->query('UPDATE member_auth_log SET regdate = ?', [date('YmdHis', time() - 61)]);
		$this->_send('other@test.invalid');
		$this->rejects(fn() => $this->_signup('other@test.invalid'), 'msg_email_code_required', '새 주소는 다시 인증해야 한다');
		$this->rejects(fn() => $this->_signup('me@test.invalid'), 'msg_email_code_required', '이전 주소의 인증은 취소된다');
	}

	public function testRejectedAddresses(): void
	{
		foreach (['', 'x', 'a@', "a@test.invalid\nBcc: b@test.invalid"] as $email)
		{
			$this->rejects(fn() => $this->_send($email), 'msg_email_code_invalid_email', json_encode($email));
		}
		Fixture::member(['email_address' => 'used@test.invalid']);
		$this->rejects(fn() => $this->_send('used@test.invalid'), null, '이미 가입한 주소');
		$this->ok(!isset($_SESSION['sociallogin_email_code']), '코드를 만들지 않는다');
	}

	/** 인증된 이메일을 받은 가입에서는 다른 주소로 인증 메일을 보낼 이유가 없다. */
	public function testNotAllowedWithTrustedEmail(): void
	{
		Fixture::memberConfig(['enable_confirm' => 'Y'], ['homepage']);
		Fixture::google();
		$this->rejects(fn() => $this->_send());
	}
}
