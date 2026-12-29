<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Framework\Session;
use Rhymix\Modules\Sociallogin\Drivers\Google;
use Rhymix\Modules\Sociallogin\Models\Token;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\Idp;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * Google One Tap의 ID 토큰으로 로그인
 */
class GoogleOneTapTest extends TestCase
{
	public function setUp(): void
	{
		parent::setUp();
		Fixture::config(['use_google_one_tap' => 'Y']);
		MockHttp::on('GET', Google::GOOGLE_JWKS_URI, ['keys' => [Idp::jwk('rsa-1')]]);
	}

	protected function _token(array $claims = [], string $kid = 'rsa-1'): string
	{
		return Idp::sign(Idp::claims($claims + [
			'iss' => 'https://accounts.google.com', 'aud' => 'google-id', 'azp' => 'google-id',
			'sub' => 'google-1', 'email' => 'sns@test.invalid', 'email_verified' => true, 'name' => '홍길동',
		]), $kid);
	}

	protected function _login(string $token)
	{
		$_SESSION['sociallogin_one_tap_nonce'] = 'nonce-1';
		return Fixture::call('Connect', 'procSocialloginGoogleOneTap', ['credential' => $token, 'current_mid' => 'board']);
	}

	public function testLoginKeepsStoredTokens(): void
	{
		Fixture::config(['use_google_one_tap' => 'Y', 'store_token' => 'Y']);
		$member_srl = Fixture::member();
		Fixture::link($member_srl, 'google', 'google-1', true, ['access_token' => Token::encrypt('old-access'), 'refresh_token' => Token::encrypt('old-refresh')]);
		$output = $this->_login($this->_token());
		$this->same([$member_srl, 1], [Session::getMemberSrl(), Fixture::memberCount()]);
		$this->same('', strval($output->getRedirectUrl()), '보고 있던 페이지를 유지한다');
		$sns = Fixture::rows('SELECT * FROM sociallogin')[0];
		$this->same(['old-access', 'old-refresh'], [Token::decrypt($sns->access_token), Token::decrypt($sns->refresh_token)]);
		$this->same([['login', 'google', 'success', null]], Fixture::logs());
		$this->ok(str_contains(Fixture::rows('SELECT content FROM sociallogin_logs')[0]->content, 'google One Tap'), '내용에서는 One Tap을 구분한다');
	}

	public function testSignup(): void
	{
		$this->_login($this->_token(['iss' => 'accounts.google.com']));
		$this->ok(Session::getMemberSrl() > 0, '가입한 후 로그인한다');
		$this->same([1, 'google-1'], [Fixture::memberCount(), Fixture::rows('SELECT service_id FROM sociallogin')[0]->service_id]);
	}

	public function testSignupNeedsAgreement(): void
	{
		Fixture::memberConfig(['agreements' => Fixture::agreements()]);
		$output = $this->_login($this->_token());
		$this->ok(str_contains($output->getRedirectUrl(), 'dispSocialloginMemberAgreement') || str_contains($output->getRedirectUrl(), 'social/agreement'), '약관 동의 화면으로 이동한다');
		$this->same([0, 0], [Session::getMemberSrl(), Fixture::memberCount()]);
	}

	public function testExistingEmailIsNotTakenOver(): void
	{
		Fixture::member(['email_address' => 'sns@test.invalid']);
		$this->rejects(fn() => $this->_login($this->_token()), 'msg_can_not_sns_login_by_email');
		$this->same([0, 0], [Session::getMemberSrl(), Fixture::count('sociallogin')]);
		$this->same([['login', 'google', 'error', 'msg_can_not_sns_login_by_email']], Fixture::logs());
	}

	public function testForgedTokens(): void
	{
		Fixture::link(Fixture::member(), 'google', 'google-1');
		foreach ([
			'다른 키로 서명' => $this->_token([], 'evil'),
			'다른 앱의 토큰' => $this->_token(['aud' => 'other', 'azp' => 'other']),
			'다른 발급자' => $this->_token(['iss' => 'https://evil.test']),
			'만료' => $this->_token(['exp' => time() - 120]),
			'다른 세션의 nonce' => $this->_token(['nonce' => 'nonce-2']),
			'nonce 없음' => $this->_token(['nonce' => null]),
			'빈 값' => '',
		] as $label => $token)
		{
			$this->rejects(fn() => $this->_login($token), 'msg_google_one_tap_failed', $label);
			$this->same(0, Session::getMemberSrl(), $label);
			$this->same(['login', 'google', 'error', 'google_one_tap_failed'], Fixture::logs()[0], $label);
		}
	}

	public function testTokenCannotBeReplayed(): void
	{
		Fixture::link(Fixture::member(), 'google', 'google-1');
		$token = $this->_token();
		$this->_login($token);
		$this->ok(!isset($_SESSION['sociallogin_one_tap_nonce']), 'nonce는 한 번만 사용한다');
		Fixture::login(null);
		$this->rejects(fn() => Fixture::call('Connect', 'procSocialloginGoogleOneTap', ['credential' => $token]), 'msg_google_one_tap_failed');
		$this->same(0, Session::getMemberSrl());
		$this->same([['login', 'google', 'success', null]], Fixture::logs(), 'nonce가 없는 요청은 기록하지 않는다');
	}

	public function testDisabledSettings(): void
	{
		foreach ([['use_google_one_tap' => 'N'], ['sns_login' => 'N'], ['sns_services' => ['naver']], ['google_client_id' => '']] as $config)
		{
			Fixture::config($config + ['use_google_one_tap' => 'Y']);
			$this->rejects(fn() => $this->_login($this->_token()), null, json_encode($config));
			$this->rejects(fn() => Fixture::call('Connect', 'procSocialloginGoogleOneTapNonce'), null, json_encode($config));
			$this->same(0, Session::getMemberSrl());
		}
	}
}
