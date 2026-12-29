<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Framework\DB;
use Rhymix\Framework\Session;
use Rhymix\Modules\Sociallogin\Models\Agreement;
use Rhymix\Modules\Sociallogin\Models\Token;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * SNS가 연결된 회원의 로그인과 콜백 검증
 */
class LoginTest extends TestCase
{
	protected function _member(array $values = []): int
	{
		$member_srl = Fixture::member($values);
		Fixture::link($member_srl, 'google', 'google-1');
		return $member_srl;
	}

	protected function _sns(): object
	{
		return Fixture::rows('SELECT * FROM sociallogin')[0];
	}

	public function testLogin(): void
	{
		foreach ([['user_id', 'email_address'], ['email_address']] as $identifiers)
		{
			Fixture::reset();
			Fixture::memberConfig(['identifiers' => $identifiers]);
			Fixture::member();
			$member_srl = $this->_member();
			Fixture::google(['name' => '바뀐 이름']);
			$this->same([$member_srl, 2, '바뀐 이름'], [Session::getMemberSrl(), Fixture::memberCount(), $this->_sns()->name], implode(', ', $identifiers));
			$this->same('google', $_SESSION['sns_login']);
		}
	}

	/** DB는 대소문자를 구분하지 않으므로 ID를 정확히 비교하지 않으면 다른 사람의 계정으로 로그인된다. */
	public function testSimilarIdIsNotSamePerson(): void
	{
		$member_srl = $this->_member();
		foreach (['GOOGLE-1', 'google-1 ', 'góogle-1'] as $id)
		{
			Fixture::login(null);
			Fixture::google(['sub' => $id, 'email' => md5($id) . '@test.invalid', 'name' => '회원' . md5($id)]);
			$this->ok(Session::getMemberSrl() > 0 && Session::getMemberSrl() !== $member_srl, "{$id}: 새 회원으로 가입해야 한다");
		}
	}

	/** 서비스가 다르면 ID가 같아도 다른 사람이다. */
	public function testSameIdOnOtherService(): void
	{
		$member_srl = Fixture::member();
		Fixture::link($member_srl, 'naver', 'google-1');
		Fixture::google();
		$this->ok(Session::getMemberSrl() !== $member_srl, '다른 서비스의 회원으로 로그인하면 안 된다');
	}

	public function testBlockedMembers(): void
	{
		foreach (['차단' => ['denied' => 'Y', 'status' => 'DENIED'], '이용 제한' => ['limit_date' => date('Ymd', time() + 86400) . '000000'], '메일 미인증' => ['denied' => 'Y', 'status' => 'UNAUTHED']] as $label => $values)
		{
			foreach ([[], Fixture::agreements()] as $agreements)
			{
				Fixture::reset();
				Fixture::memberConfig(['agreements' => $agreements]);
				$this->_member($values);
				$this->rejects(fn() => Fixture::google(), null, $label);
				$this->same(0, Session::getMemberSrl(), "{$label}: 로그인되면 안 된다");
				$this->ok(!isset($_SESSION['sociallogin_pending_login']), "{$label}: 약관 동의로 넘어가지 않는다");
			}
		}
	}

	public function testDeletedMemberCanJoinAgain(): void
	{
		$old = $this->_member();
		DB::getInstance()->query('DELETE FROM `member` WHERE member_srl = ?', [$old]);
		Fixture::google();
		$this->ok(Session::getMemberSrl() > 0 && Session::getMemberSrl() !== $old, '새로 가입한다');
		$this->same([1, Session::getMemberSrl()], [Fixture::count('sociallogin'), (int)$this->_sns()->member_srl], '예전 연결은 지운다');
	}

	public function testDisabledSettings(): void
	{
		$this->_member();
		Fixture::config(['sns_login' => 'N']);
		$this->rejects(fn() => Fixture::google(), 'msg_not_sns_login');
		Fixture::config(['sns_services' => ['naver']]);
		$this->rejects(fn() => Fixture::google(), null, '꺼진 서비스');
		$this->same(0, Session::getMemberSrl());
	}

	public function testAlreadyLoggedIn(): void
	{
		$this->_member();
		$other = Fixture::member();
		Fixture::login($other);
		$this->rejects(fn() => Fixture::google(), 'already_logged');
		$this->same($other, Session::getMemberSrl());
	}

	public function testForgedCallback(): void
	{
		$this->_member();
		$callback = fn(array $vars = []) => Fixture::call('Connect', 'procSocialloginCallback', $vars + ['service' => 'google', 'code' => 'c', 'state' => 'state-1']);

		$_SESSION['sociallogin_auth'] = ['state' => ''];
		$this->rejects($callback, null, '인증을 시작하지 않은 세션');
		Fixture::startAuth('naver');
		$this->rejects($callback, null, '다른 서비스로 시작한 인증');
		Fixture::startAuth('google');
		$this->rejects(fn() => $callback(['service' => 'facebook']), null, '지원하지 않는 서비스');
		$this->rejects(fn() => $callback(['state' => 'other']), null, '다른 state');
		$this->ok(!isset($_SESSION['sociallogin_auth']), '실패한 인증은 다시 시도할 수 없다');
		$this->same([0, 0], [count(MockHttp::$requests), Session::getMemberSrl()]);
	}

	public function testCallbackIsUsedOnce(): void
	{
		$this->_member();
		Fixture::google();
		Fixture::login(null);
		$this->ok(!isset($_SESSION['sociallogin_auth']), '인증 세션은 남지 않는다');
		$this->rejects(fn() => Fixture::call('Connect', 'procSocialloginCallback', ['service' => 'google', 'code' => 'code-1', 'state' => 'state-1']));
		$this->same(0, Session::getMemberSrl());
	}

	public function testUnknownAuthType(): void
	{
		$this->_member();
		$this->rejects(fn() => Fixture::google([], 'admin'), 'msg_not_exist_type');
		$this->same(0, Session::getMemberSrl());
	}

	/** 프로필 조회에 실패하면 이미 발급된 토큰을 되돌린다. */
	public function testProfileFailureRevokesToken(): void
	{
		$this->rejects(fn() => Fixture::google(['sub' => '']));
		$this->same('google-access', MockHttp::sent('https://oauth2.googleapis.com/revoke')[0]->body['token']);
		$this->same([0, 1], [Fixture::memberCount(), Fixture::count('sociallogin_logs')]);
	}

	public function testTokenStorage(): void
	{
		$this->_member();
		Fixture::google();
		$this->same([null, null], [$this->_sns()->access_token, $this->_sns()->refresh_token], '기본값은 저장하지 않는다');

		Fixture::config(['store_token' => 'Y']);
		Fixture::login(null);
		Fixture::google();
		$sns = $this->_sns();
		$this->ok(!str_contains($sns->access_token . $sns->refresh_token, 'google-'), 'DB에서 토큰이 보이면 안 된다');
		$this->same(['google-access', 'google-refresh'], [Token::decrypt($sns->access_token), Token::decrypt($sns->refresh_token)]);

		// Google은 두 번째 로그인부터 refresh 토큰을 보내지 않는다
		Fixture::login(null);
		Fixture::startAuth('google');
		MockHttp::on('POST', 'https://oauth2.googleapis.com/token', ['access_token' => 'second-access']);
		Fixture::call('Connect', 'procSocialloginCallback', ['service' => 'google', 'code' => 'c', 'state' => 'state-1']);
		$this->same(['second-access', 'google-refresh'], [Token::decrypt($this->_sns()->access_token), Token::decrypt($this->_sns()->refresh_token)], '기존 refresh 토큰을 유지한다');
	}

	public function testNewAgreementHoldsLogin(): void
	{
		$member_srl = $this->_member();
		Fixture::memberConfig(['agreements' => Fixture::agreements()]);
		$this->ok(str_contains(Fixture::google()->getRedirectUrl(), 'dispSocialloginMemberAgreement'), '약관 화면으로 이동');
		$this->same(0, Session::getMemberSrl(), '동의하기 전에는 로그인되지 않는다');
		$this->rejects(fn() => Fixture::call('User', 'procSocialloginMemberAgreement', ['accept_agreement' => [2 => 'Y']]), 'msg_agreement_required');
		$this->same(0, Session::getMemberSrl());

		Fixture::call('User', 'procSocialloginMemberAgreement', ['accept_agreement' => [1 => 'Y']]);
		$this->same([$member_srl, 2], [Session::getMemberSrl(), Fixture::count('member_agreed', 'member_srl = ?', [$member_srl])]);
		$this->same([], Agreement::getPendingAgreements($member_srl), '선택 약관을 거부해도 다시 묻지 않는다');

		Fixture::login(null);
		Fixture::google();
		$this->same($member_srl, Session::getMemberSrl(), '다음에는 바로 로그인된다');
	}

	public function testPendingLoginExpires(): void
	{
		$this->_member();
		Fixture::memberConfig(['agreements' => Fixture::agreements()]);
		Fixture::google();
		$_SESSION['sociallogin_pending_login']['time'] = time() - Agreement::PENDING_LOGIN_LIFETIME - 1;
		$this->rejects(fn() => Fixture::call('User', 'procSocialloginMemberAgreement', ['accept_agreement' => [1 => 'Y']]), 'msg_agreement_expired');
		$this->ok(!isset($_SESSION['sociallogin_pending_login']), '만료된 로그인은 지운다');
		$this->same(0, Session::getMemberSrl());
	}

	/** 동의를 기다리는 동안 차단되거나 탈퇴한 회원 */
	public function testPendingLoginRechecksMember(): void
	{
		foreach (["UPDATE `member` SET denied = 'Y' WHERE member_srl = ?", 'DELETE FROM `member` WHERE member_srl = ?'] as $query)
		{
			Fixture::reset();
			Fixture::memberConfig(['agreements' => Fixture::agreements()]);
			$member_srl = $this->_member();
			Fixture::google();
			DB::getInstance()->query($query, [$member_srl]);
			\Rhymix\Framework\Cache::clearAll();
			$this->rejects(fn() => Fixture::call('User', 'procSocialloginMemberAgreement', ['accept_agreement' => [1 => 'Y']]), null, $query);
			$this->same(0, Session::getMemberSrl(), $query);
		}
	}

	public function testStartAuth(): void
	{
		$start = fn(array $vars = []) => Fixture::call('User', 'dispSocialloginConnectSns', $vars + ['service' => 'google', 'type' => 'login']);
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/140.0';
		$this->ok(str_starts_with($start()->getRedirectUrl(), 'https://accounts.google.com/'), 'SNS로 이동');
		$first = $_SESSION['sociallogin_auth']['state'];
		$start();
		$this->ok(strlen($first) >= 32 && $first !== $_SESSION['sociallogin_auth']['state'], 'state는 매번 새로 만든다');

		$this->rejects(fn() => $start(['service' => 'facebook']), 'msg_not_support_service_login');
		$this->rejects(fn() => $start(['type' => '']), null, 'type 없음');
		$this->rejects(fn() => $start(['type' => 'register']), 'msg_not_logged');
		Fixture::config(['google_client_secret' => '']);
		$this->rejects($start, null, 'API 키가 없음');
		Fixture::login(Fixture::member());
		$this->rejects($start, 'already_logged');
	}

	public function testLogs(): void
	{
		$callback = fn(array $vars) => Fixture::call('Connect', 'procSocialloginCallback', $vars + ['service' => 'google', 'state' => 'state-1']);
		$check = function(array $expected, string $label) {
			$this->same([$expected], Fixture::logs(), $label);
			DB::getInstance()->query('DELETE FROM sociallogin_logs');
		};

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/140.0';
		Fixture::call('User', 'dispSocialloginConnectSns', ['service' => 'google', 'type' => 'login']);
		$regdate = Fixture::rows('SELECT regdate FROM sociallogin_logs')[0]->regdate;
		$this->ok(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $regdate) && abs(time() - strtotime($regdate)) < 60, "기록한 시각: {$regdate}");
		$check(['auth_request', 'google', null, null], '인증 요청은 아직 결과가 없다');

		$member_srl = $this->_member();
		Fixture::google();
		$check(['login', 'google', 'success', null], '로그인');
		$this->rejects(fn() => Fixture::google(), 'already_logged');
		$check(['login', 'google', 'error', 'already_logged'], '예외로 중단된 로그인');
		Fixture::login(null);

		Fixture::startAuth('google');
		$this->rejects(fn() => $callback(['error' => 'access_denied']), 'msg_google_access_denied');
		$check(['login', 'google', 'cancel', 'access_denied'], '사용자 취소');
		Fixture::startAuth('google');
		$this->rejects(fn() => $callback(['error' => 'access_denied', 'state' => 'other']), 'msg_invalid_request');
		$check(['login', 'google', 'error', 'invalid_state'], '위조된 취소');
		$this->rejects(fn() => Fixture::google(['sub' => '']));
		$check(['login', 'google', 'error', 'profile_error'], '프로필 조회 실패');
		$this->rejects(fn() => Fixture::google([], 'admin'), 'msg_not_exist_type');
		$check(['unknown', 'google', 'error', 'msg_not_exist_type'], '알 수 없는 타입');

		DB::getInstance()->query("UPDATE `member` SET limit_date = ? WHERE member_srl = ?", [date('Ymd', time() + 86400) . '000000', $member_srl]);
		\Rhymix\Framework\Cache::clearAll();
		$this->rejects(fn() => Fixture::google());
		$check(['login', 'google', 'error', 'login_failed'], '번역된 문구는 오류 코드로 저장하지 않는다');

		\Rhymix\Modules\Sociallogin\Base::logRecord('somethingElse', new \stdClass);
		$check(['unknown', null, null, null], '알 수 없는 동작');
		\Rhymix\Modules\Sociallogin\Base::logRecord('procSocialloginCallback', (object)['type' => 'login', 'sns' => '', 'service' => '', 'result' => '', 'msg' => 'x']);
		$this->same(1, Fixture::count('sociallogin_logs', 'service IS NULL AND result IS NULL AND error_code IS NULL'), '빈 문자열은 NULL로 저장한다');
		$check(['login', null, null, null], '빈 문자열');
	}

	/** DB 오류의 문구에는 쿼리와 회원 정보가 들어 있을 수 있다. */
	public function testDatabaseErrorIsNotLogged(): void
	{
		$controller = \Rhymix\Modules\Sociallogin\Controllers\Connect::getInstance();
		$controller->act = 'procSocialloginCallback';
		foreach ([new \Rhymix\Framework\Exceptions\DBError('SECRET-SQL'), new \Rhymix\Framework\Exceptions\QueryError('SECRET-SQL'), new \Rhymix\Framework\Helpers\DBResultHelper(-1, 'SECRET-SQL')] as $failure)
		{
			DB::getInstance()->query('DELETE FROM sociallogin_logs');
			self::invoke($controller, '_logAuthResult', 'login', 'google', 'google', $failure);
			$this->same([['login', 'google', 'error', 'login_failed']], Fixture::logs(), get_class($failure));
			$content = Fixture::rows('SELECT content FROM sociallogin_logs')[0]->content;
			$this->ok(!str_contains($content, 'SECRET-SQL') && str_contains($content, get_class($failure)), $content);
		}
	}
}
