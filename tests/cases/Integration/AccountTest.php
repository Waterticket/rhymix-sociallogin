<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Framework\Session;
use Rhymix\Modules\Sociallogin\Controllers\EventHandlers;
use Rhymix\Modules\Sociallogin\Models\Token;
use Rhymix\Modules\Sociallogin\Models\User;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * 로그인한 회원의 SNS 추가 연결, 해제, 본인 확인, 비밀번호 변경, 탈퇴
 */
class AccountTest extends TestCase
{
	protected const REVOKE = 'https://oauth2.googleapis.com/revoke';

	protected int $_member = 0;

	public function setUp(): void
	{
		parent::setUp();
		MockHttp::on('POST', self::REVOKE, MockHttp::response(200));
		$this->_member = Fixture::member();
		Fixture::login($this->_member);
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/140.0';
	}

	protected function _verify(string $key = 'sociallogin_register_auth', array $values = []): void
	{
		$_SESSION[$key] = $values + ['member_srl' => $this->_member, 'time' => time()];
	}

	/** SNS를 연결하지 않은 회원은 본인 확인 상태가 없어도 회원 모듈의 비밀번호 확인 화면으로 그대로 진행한다. */
	public function testMemberWithoutSnsIsNotRedirected(): void
	{
		$module = (object)['act' => 'dispMemberModifyInfo'];
		Fixture::newRequest();
		EventHandlers::getInstance()->triggerBeforeModuleHandler($module);
		$this->ok(!isset($_SESSION['sociallogin_target']), 'SNS 인증으로 보내지 않는다');
		$this->rejects(fn() => Fixture::call('User', 'dispSocialloginMemberAuthRecheck'), 'msg_invalid_request', '인증 화면을 직접 열기');
	}

	// ---- 추가 연결 ----

	public function testLinkNeedsVerification(): void
	{
		$start = fn() => Fixture::call('User', 'dispSocialloginConnectSns', ['service' => 'google', 'type' => 'register'])->getRedirectUrl();
		$this->ok(str_contains($start(), 'dispSocialloginMemberAuthRecheck'), '본인 확인 화면으로 이동');
		$this->rejects(fn() => Fixture::google([], 'register'), 'msg_register_auth_required', '콜백을 직접 호출');

		$this->_verify('sociallogin_register_auth', ['time' => time() - User::RECHECK_AUTH_LIFETIME]);
		$this->rejects(fn() => Fixture::google([], 'register'), 'msg_register_auth_required', '만료');
		$this->_verify('sociallogin_register_auth', ['member_srl' => $this->_member + 1]);
		$this->rejects(fn() => Fixture::google([], 'register'), 'msg_register_auth_required', '다른 회원의 본인 확인');
		$this->same(0, Fixture::count('sociallogin'));

		$this->_verify();
		$this->ok(str_starts_with($start(), 'https://accounts.google.com/'), 'SNS로 이동');
		$redirect_url = Fixture::google([], 'register')->getRedirectUrl();
		$this->ok(preg_match("~(?:mid=|/)board\b~", $redirect_url) && str_contains($redirect_url, 'dispSocialloginSnsManage'), "보고 있던 메뉴의 SNS 관리 화면으로 이동: {$redirect_url}");
		$this->same([$this->_member, 1], [(int)Fixture::rows('SELECT member_srl FROM sociallogin')[0]->member_srl, Fixture::memberCount()]);
	}

	public function testLinkConflicts(): void
	{
		$this->_verify();
		Fixture::link(Fixture::member(), 'google', 'google-1');
		$this->rejects(fn() => Fixture::google([], 'register'), 'msg_already_registed_sns', '다른 회원에게 연결된 SNS');
		Fixture::link($this->_member, 'google', 'google-2');
		$this->rejects(fn() => Fixture::google(['sub' => 'google-3'], 'register'), null, '이미 같은 서비스가 연결된 회원');
		$this->same([['register', 'google', 'error', 'msg_already_registed_sns'], ['register', 'google', 'error', 'invalid_request']], Fixture::logs());
		$this->same(['google-1', 'google-2'], array_column(Fixture::rows('SELECT service_id FROM sociallogin ORDER BY service_id'), 'service_id'));
	}

	public function testPasswordVerification(): void
	{
		$verify = fn(string $password) => Fixture::call('User', 'procSocialloginMemberAuthPassword', ['password' => $password]);
		foreach (['', 'wrong'] as $password)
		{
			$this->rejects(fn() => $verify($password), null, json_encode($password));
			$this->same(false, User::isRegisterVerified());
		}
		$verify(Fixture::PASSWORD);
		$this->same(true, User::isRegisterVerified());

		// SNS로 가입한 회원의 비밀번호는 임의의 값이므로 SNS로만 확인한다
		unset($_SESSION['sociallogin_register_auth']);
		Fixture::link($this->_member, 'google', 'google-1');
		$this->rejects(fn() => $verify(Fixture::PASSWORD), null, 'SNS로 가입한 회원');
		Fixture::login(null);
		$this->rejects(fn() => $verify(Fixture::PASSWORD), null, '비회원');
	}

	// ---- SNS 재인증 ----

	public function testRecheckOnlyAcceptsOwnAccount(): void
	{
		Fixture::link($this->_member, 'google', 'google-1');
		Fixture::link(Fixture::member(), 'google', 'google-2');
		foreach (['google-2', 'google-3'] as $id)
		{
			$_SESSION['sociallogin_target'] = 'dispMemberModifyInfo';
			$this->rejects(fn() => Fixture::google(['sub' => $id], 'recheck'), 'msg_invalid_sns_account', $id);
			$this->ok(!isset($_SESSION['rechecked_password_step']), "{$id}: 인증된 상태가 되면 안 된다");
		}
		$this->same(array_fill(0, 2, ['recheck', 'google', 'error', 'msg_invalid_sns_account']), Fixture::logs());
		Fixture::google([], 'recheck');
		$this->same(['recheck', 'google', 'success', null], Fixture::logs()[2]);
		$this->same('VALIDATE_PASSWORD', $_SESSION['rechecked_password_step']);
	}

	/** 용도가 다른 인증을 서로 바꿔 쓸 수 없어야 한다. */
	public function testRecheckIsLimitedToItsPurpose(): void
	{
		Fixture::link($this->_member, 'google', 'google-1');
		foreach (['dispSocialloginSnsManage' => [true, false, false], 'dispMemberModifyPassword' => [false, true, false], 'dispMemberLeave' => [false, true, true]] as $target => $expected)
		{
			unset($_SESSION['sociallogin_register_auth'], $_SESSION['rechecked_password_step'], $_SESSION['sociallogin_leave_auth']);
			$_SESSION['sociallogin_target'] = $target;
			Fixture::google([], 'recheck');
			$this->same($expected, [User::isRegisterVerified(), isset($_SESSION['rechecked_password_step']), User::isLeaveVerified()], "{$target}: [추가 연결, 정보 수정, 탈퇴]");
		}
	}

	public function testRecheckExpires(): void
	{
		$handle = function () {
			Fixture::newRequest();
			$module = (object)['act' => 'dispMemberInfo'];
			EventHandlers::getInstance()->triggerBeforeModuleHandler($module);
			return $_SESSION['rechecked_password_step'] ?? null;
		};
		$_SESSION['rechecked_password_step'] = 'VALIDATE_PASSWORD';
		$_SESSION['sociallogin_recheck_time'] = time() - User::RECHECK_AUTH_LIFETIME + 60;
		$this->same('VALIDATE_PASSWORD', $handle(), '유효 시간 안');
		$_SESSION['sociallogin_recheck_time'] = time() - User::RECHECK_AUTH_LIFETIME;
		$this->same(null, $handle(), '만료');
		$_SESSION['rechecked_password_step'] = 'VALIDATE_PASSWORD';
		$this->same('VALIDATE_PASSWORD', $handle(), '비밀번호로 인증한 상태는 코어의 규칙을 따른다');
	}

	// ---- 연결 해제 ----

	public function testUnlink(): void
	{
		$clear = fn(string $service) => Fixture::call('User', 'procSocialloginSnsClear', ['service' => $service]);
		$other = Fixture::member();
		Fixture::link($this->_member, 'google', 'google-1', true, ['access_token' => Token::encrypt('stored')]);
		Fixture::link($other, 'google', 'google-2');
		$this->rejects(fn() => $clear('naver'), null, '연결하지 않은 서비스');
		$this->rejects(fn() => $clear('facebook'), null, '지원하지 않는 서비스');
		$this->rejects(fn() => $clear(''), null, '서비스 없음');

		$clear('google');
		$this->same([$other], array_map('intval', array_column(Fixture::rows('SELECT member_srl FROM sociallogin'), 'member_srl')), '자신의 연결만 해제한다');
		$this->same([['sns_clear', 'google', 'success', null]], Fixture::logs());
		$this->same('stored', MockHttp::sent(self::REVOKE)[0]->body['token'], '암호화한 토큰을 복원하여 파기한다');
		$this->same(2, Fixture::count('sociallogin_user'), '재가입 확인용 ID는 남긴다');

		Fixture::login(null);
		$this->rejects(fn() => $clear('google'), 'msg_not_logged');
	}

	/** SNS로만 로그인하는 사이트에서 마지막 SNS를 해제하면 다시 로그인할 수 없다. */
	public function testLastSnsCannotBeUnlinked(): void
	{
		Fixture::config(['default_signup' => 'N']);
		Fixture::link($this->_member, 'google', 'google-1');
		$clear = fn() => Fixture::call('User', 'procSocialloginSnsClear', ['service' => 'google']);
		$this->rejects($clear, 'msg_not_clear_sns_one');
		Fixture::link($this->_member, 'naver', 'naver-1');
		$clear();
		$this->same('naver', Fixture::rows('SELECT service FROM sociallogin')[0]->service);
	}

	public function testUnlinkSurvivesProviderFailure(): void
	{
		MockHttp::on('POST', self::REVOKE, null);
		Fixture::link($this->_member, 'google', 'google-1', true, ['access_token' => 'enc:rhymix:broken', 'refresh_token' => 'enc:rhymix:broken']);
		Fixture::call('User', 'procSocialloginSnsClear', ['service' => 'google']);
		$this->same(0, Fixture::count('sociallogin'), '복호화할 수 없는 토큰');
		$this->logged('could not be decrypted');

		Fixture::link($this->_member, 'google', 'google-1', true, ['access_token' => 'plain']);
		Fixture::call('User', 'procSocialloginSnsClear', ['service' => 'google']);
		$this->same([0, 1], [Fixture::count('sociallogin'), count(MockHttp::sent(self::REVOKE))], 'SNS 연결 실패');
	}

	// ---- 탈퇴 ----

	public function testLeave(): void
	{
		$leave = fn() => Fixture::call('User', 'procSocialloginMemberLeave');
		Fixture::link($this->_member, 'google', 'google-1');
		$this->rejects($leave, 'msg_leave_auth_required', '인증 없음');
		$this->_verify('sociallogin_leave_auth', ['time' => time() - User::LEAVE_AUTH_LIFETIME]);
		$this->rejects($leave, 'msg_leave_auth_required', '만료');
		$this->_verify('sociallogin_leave_auth', ['member_srl' => $this->_member + 1]);
		$this->rejects($leave, 'msg_leave_auth_required', '다른 회원의 인증');

		$this->_verify('sociallogin_leave_auth');
		Fixture::config(['delete_member_forbid' => 'Y']);
		$this->rejects($leave, 'msg_delete_member_forbidden', '탈퇴를 막은 사이트');
		$this->same(1, Fixture::memberCount());

		Fixture::config();
		$leave();
		$this->same([0, 0, 0], [Fixture::memberCount(), Fixture::count('sociallogin'), Session::getMemberSrl()]);
	}

	/** 가입한 뒤에 추가로 연결한 SNS만으로는 탈퇴할 수 없다. */
	public function testLeaveNeedsSignupSns(): void
	{
		Fixture::link($this->_member, 'google', 'google-1', false);
		$_SESSION['sociallogin_target'] = 'dispMemberLeave';
		$this->rejects(fn() => Fixture::google([], 'recheck'), 'msg_invalid_sns_account');
		$this->same(false, User::isLeaveVerified());
	}

	/** 관리자가 회원을 삭제할 때 관리자 자신의 SNS 토큰이 파기되면 안 된다. */
	public function testAdminDeletingMemberKeepsOwnToken(): void
	{
		Fixture::link($this->_member, 'google', 'google-1', true, ['access_token' => Token::encrypt('member-token')]);
		Fixture::link($this->_member, 'facebook', 'old', true);
		Fixture::loginAdmin();
		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('google', 'token', ['access' => 'admin-token', 'refresh' => '']);
		\Rhymix\Modules\Sociallogin\Base::setDriverAuthData('google', 'profile', ['sns_id' => 'admin-google']);
		$this->ok(\MemberController::getInstance()->deleteMember($this->_member)->toBool(), '삭제 성공');
		$this->same(['member-token'], array_map(fn($request) => $request->body['token'], MockHttp::sent(self::REVOKE)));
		$this->same([0, 1], [Fixture::count('sociallogin'), Fixture::count('sociallogin_logs', "category = 'delete_member'")], '지원이 끝난 서비스의 연결도 지운다');
		$this->same([['delete_member', null, 'success', null]], Fixture::logs(), '여러 서비스가 연결될 수 있으므로 서비스는 비워 둔다');
	}

	// ---- 비밀번호와 추가 정보 ----

	public function testModifyPassword(): void
	{
		$modify = fn(string $first, string $second) => Fixture::call('User', 'procSocialloginMemberModifyPassword', ['password1' => $first, 'password2' => $second]);
		$check = fn(string $password) => \MemberModel::isValidPassword(Fixture::rows('SELECT password FROM member WHERE member_srl = ?', [$this->_member])[0]->password, $password);
		$this->rejects(fn() => $modify('New-pass-5678', 'New-pass-5678'), null, '재인증 없음');
		$_SESSION['rechecked_password_step'] = 'VALIDATE_PASSWORD';
		$this->rejects(fn() => $modify('New-pass-5678', 'other'), null, '서로 다른 비밀번호');
		$this->rejects(fn() => $modify('1', '1'), null, '약한 비밀번호');
		$this->rejects(fn() => Fixture::call('User', 'procSocialloginMemberModifyPassword'), null, '비밀번호 없음');
		$this->same(true, $check(Fixture::PASSWORD));

		$modify('New-pass-5678', 'New-pass-5678');
		$this->same(true, $check('New-pass-5678'));
		$this->rejects(fn() => $modify('Third-pass-9999', 'Third-pass-9999'), null, '한 번의 인증으로 다시 변경');
	}

	public function testAddInfoOnlyFillsEmptyFields(): void
	{
		$add = fn(array $vars) => Fixture::call('User', 'procSocialloginMemberAddInfo', $vars);
		$this->rejects(fn() => $add(['homepage' => 'https://home.test']), null, '약관 동의를 거치지 않음');
		$_SESSION['sociallogin_add_info'] = ['member_srl' => $this->_member + 1, 'redirect_url' => '/'];
		$this->rejects(fn() => $add(['homepage' => 'https://home.test']), null, '다른 회원');

		$before = Fixture::rows('SELECT * FROM member WHERE member_srl = ?', [$this->_member])[0];
		$_SESSION['sociallogin_add_info'] = ['member_srl' => $this->_member, 'redirect_url' => '/'];
		$add(['homepage' => 'https://home.test', 'email_address' => 'stolen@test.invalid', 'nick_name' => '바꾼이름', 'user_id' => 'changed', 'password' => 'Hacked-1234', 'is_admin' => 'Y']);
		$after = Fixture::rows('SELECT * FROM member WHERE member_srl = ?', [$this->_member])[0];
		foreach (['email_address', 'nick_name', 'user_id', 'password', 'is_admin'] as $name)
		{
			$this->same($before->{$name}, $after->{$name}, "{$name}: 이미 입력된 값은 바꿀 수 없다");
		}
		$this->same('https://home.test', $after->homepage);
		$this->ok(!isset($_SESSION['rechecked_password_step']) && !isset($_SESSION['sociallogin_add_info']), '재인증 상태가 남지 않는다');
	}

	// ---- 화면 ----

	public function testManageScreenEscapesNames(): void
	{
		Fixture::link($this->_member, 'google', 'google-1', true, ['name' => '<script>alert(1)</script>', 'profile_url' => 'javascript:alert(1)']);
		Fixture::link($this->_member, 'twitter', 'x-1', true, ['name' => 'user', 'profile_url' => 'https://x.com/"onclick="alert(1)']);
		Fixture::call('User', 'dispSocialloginSnsManage');
		$html = implode('', array_map(fn($service) => $service->sns_status ?? '', \Context::get('sns_services')));
		$this->ok(!str_contains($html, '<script') && !str_contains($html, 'javascript:') && !str_contains($html, '"onclick'), $html);
	}

	public function testScreensRespectSettings(): void
	{
		Fixture::config(['sns_manage' => 'N', 'sns_profile' => 'N']);
		$this->rejects(fn() => Fixture::call('User', 'dispSocialloginSnsManage'), null, 'SNS 관리 꺼짐');
		$this->rejects(fn() => Fixture::call('User', 'dispSocialloginSnsProfile', ['member_srl' => $this->_member]), null, 'SNS 프로필 꺼짐');
		Fixture::config();
		$this->rejects(fn() => Fixture::call('User', 'dispSocialloginSnsProfile', ['member_srl' => 99999999]), null, '없는 회원');
		Fixture::login(null);
		$this->rejects(fn() => Fixture::call('User', 'dispSocialloginSnsManage'), 'msg_not_logged');
	}
}
