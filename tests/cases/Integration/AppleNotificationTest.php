<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\Idp;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * Apple이 보내는 계정 변경 알림
 */
class AppleNotificationTest extends TestCase
{
	protected const JWKS = 'https://appleid.apple.com/auth/keys';

	protected int $_member_srl = 0;

	public function setUp(): void
	{
		parent::setUp();
		Fixture::config(['apple_client_id' => 'org.test.login', 'apple_app_id' => 'org.test.app']);
		MockHttp::on('GET', self::JWKS, ['keys' => [Idp::jwk('rsa-1')]]);
		$this->_member_srl = Fixture::member();
		Fixture::link($this->_member_srl, 'apple', 'apple-1', true, ['access_token' => 'a', 'refresh_token' => 'r']);
	}

	protected function _claims(string $type, array $claims = [], array $event = []): array
	{
		return $claims + ['iss' => 'https://appleid.apple.com', 'aud' => 'org.test.app', 'iat' => time(), 'jti' => 'j',
			'events' => $event + ['type' => $type, 'sub' => 'apple-1', 'event_time' => time()]];
	}

	protected function _send($payload): int
	{
		return Fixture::call('Connect', 'procSocialloginAppleNotification', ['payload' => $payload])->getHttpStatusCode();
	}

	protected function _link(): ?object
	{
		return Fixture::rows("SELECT * FROM sociallogin WHERE service = 'apple'")[0] ?? null;
	}

	public function testEmailForwarding(): void
	{
		foreach (['email-disabled' => 'N', 'email-enabled' => 'Y'] as $type => $expected)
		{
			$this->same(200, $this->_send(Idp::sign($this->_claims($type))));
			$this->same([$expected, 'r'], [$this->_link()->email_forwarding, $this->_link()->refresh_token], $type);
		}
		$logs = Fixture::rows('SELECT * FROM sociallogin_logs');
		$this->same([2, 'sns_notification', $this->_member_srl], [count($logs), $logs[0]->category, (int)$logs[0]->member_srl]);
		$this->same(array_fill(0, 2, ['sns_notification', 'apple', 'success', null]), Fixture::logs());
		$this->ok(str_contains($logs[0]->content, '메일 전달 꺼짐'), $logs[0]->content);
	}

	/** 가린 이메일을 쓰는 회원의 메일 수신 여부는 Apple에서 선택한 대로 바꾸되, 사이트에서 직접 거부한 것은 되돌리지 않는다. */
	public function testMailingFollowsForwarding(): void
	{
		$relay = 'x1@privaterelay.appleid.com';
		$cases = [
			// 회원의 이메일, 처음 수신 여부, 전달을 끈 뒤, 전달을 켠 뒤
			'수신 허용' => [$relay, 'Y', ['N', 'M'], ['Y', 'Y']],
			'직접 거부' => [$relay, 'N', ['N', 'N'], ['N', 'Y']],
			'다른 이메일 사용' => ['real@test.invalid', 'Y', ['Y', 'N'], ['Y', 'Y']],
		];
		foreach ($cases as $label => [$email, $before, $disabled, $enabled])
		{
			\Rhymix\Framework\DB::getInstance()->query('UPDATE member SET email_address = ?, allow_mailing = ? WHERE member_srl = ?', [$email, $before, $this->_member_srl]);
			\MemberController::clearMemberCache($this->_member_srl);
			// 같은 알림이 두 번 와도 결과가 같아야 한다
			foreach (['email-disabled' => $disabled, 'email-disabled ' => $disabled, 'email-enabled' => $enabled] as $type => $expected)
			{
				$this->same(200, $this->_send(Idp::sign($this->_claims(trim($type), [], ['email' => strtoupper($relay), 'is_private_email' => 'true']))));
				$allow_mailing = Fixture::rows('SELECT allow_mailing FROM member WHERE member_srl = ?', [$this->_member_srl])[0]->allow_mailing;
				$this->same($expected, [$allow_mailing, $this->_link()->email_forwarding], "{$label}: {$type}");
				$this->same($allow_mailing, \MemberModel::getMemberInfoByMemberSrl($this->_member_srl)->allow_mailing, "{$label}: 회원 정보 캐시");
			}
		}
		$this->same(1, Fixture::count('sociallogin_logs', "content LIKE '%메일 수신을 해제함%'"));
		$this->same(1, Fixture::count('sociallogin_logs', "content LIKE '%메일 수신을 다시 허용함%'"));
	}

	/** 연결이 남아 있어야 다시 동의한 회원이 기존 계정으로 로그인할 수 있다. */
	public function testConsentRevokedKeepsLink(): void
	{
		$this->same(200, $this->_send(Idp::sign($this->_claims('consent-revoked'))));
		$this->same(['apple-1', '', ''], [$this->_link()->service_id, $this->_link()->access_token, $this->_link()->refresh_token]);
	}

	public function testAccountDeletedRemovesOnlyThatLink(): void
	{
		Fixture::link($this->_member_srl, 'google', 'apple-1');
		Fixture::link(Fixture::member(), 'apple', 'apple-2');
		$this->same(200, $this->_send(Idp::sign($this->_claims('account-deleted'))));
		$this->same(['google', 'apple-2'], [Fixture::rows('SELECT service FROM sociallogin WHERE member_srl = ?', [$this->_member_srl])[0]->service, $this->_link()->service_id]);
		$this->same(2, Fixture::memberCount(), '회원은 유지한다');
	}

	public function testAcceptedFormats(): void
	{
		$event = ['type' => 'email-disabled', 'sub' => 'apple-1', 'event_time' => time() * 1000];
		foreach (['JSON 문자열' => ['events' => json_encode($event)], '밀리초' => ['events' => $event], 'Services ID' => ['aud' => 'org.test.login']] as $label => $claims)
		{
			\Rhymix\Framework\DB::getInstance()->query("UPDATE sociallogin SET email_forwarding = ''");
			$this->same([200, 'N'], [$this->_send(Idp::sign($this->_claims('email-disabled', $claims))), $this->_link()->email_forwarding], $label);
		}
	}

	public function testForgedNotification(): void
	{
		$claims = $this->_claims('account-deleted');
		$forged = [
			'다른 키의 서명' => Idp::sign($claims, 'rsa-2'),
			'같은 kid로 위조' => substr(Idp::sign($claims), 0, -8) . 'AAAAAAAA',
			'서명 없음' => Idp::forge(['alg' => 'none', 'kid' => 'rsa-1'], $claims),
			'대칭키' => Idp::forge(['alg' => 'HS256', 'kid' => 'rsa-1'], $claims, 'x'),
			'다른 앱' => Idp::sign(['aud' => 'other'] + $claims),
			'다른 발급자' => Idp::sign(['iss' => 'https://evil.test'] + $claims),
			'이벤트 없음' => Idp::sign(array_diff_key($claims, ['events' => 1])),
			'sub 배열' => Idp::sign($this->_claims('account-deleted', [], ['sub' => ['apple-1']])),
			'JWT가 아님' => 'x', '빈 값' => '', '배열' => ['x'], '너무 긴 값' => str_repeat('a', 8193),
		];
		foreach ($forged as $label => $payload)
		{
			$this->same(400, $this->_send($payload), $label);
			$this->ok($this->_link() !== null, "{$label}: 연결이 유지되어야 한다");
		}
	}

	/** 예전 알림을 다시 보내 새로 만든 연결을 지울 수 없다. */
	public function testOldEventIsIgnored(): void
	{
		\Rhymix\Framework\DB::getInstance()->query('UPDATE sociallogin SET regdate = ?', [date('YmdHis')]);
		$this->same(200, $this->_send(Idp::sign($this->_claims('account-deleted', [], ['event_time' => time() - 3600]))));
		$this->ok($this->_link() !== null, '연결이 유지되어야 한다');
	}

	public function testNothingToDo(): void
	{
		$this->same(200, $this->_send(Idp::sign($this->_claims('account-deleted', [], ['sub' => 'unknown']))), '모르는 사용자');
		$this->same(200, $this->_send(Idp::sign($this->_claims('future-event'))), '모르는 이벤트');
		$this->same([1, 0], [Fixture::count('sociallogin'), Fixture::count('sociallogin_logs')]);
	}

	/** Apple의 공개키를 받지 못하면 알림을 처리한 것으로 응답하지 않는다. */
	public function testKeyServerFailure(): void
	{
		MockHttp::on('GET', self::JWKS, MockHttp::response(503));
		$this->same(500, $this->_send(Idp::sign($this->_claims('account-deleted'))));
		MockHttp::on('GET', self::JWKS, null);
		$this->same(500, $this->_send(Idp::sign($this->_claims('account-deleted'))), '연결 실패');
	}

	public function testNotConfigured(): void
	{
		Fixture::config(['sns_services' => ['google']]);
		$this->same(400, $this->_send(Idp::sign($this->_claims('account-deleted', ['aud' => '']))));
	}
}
