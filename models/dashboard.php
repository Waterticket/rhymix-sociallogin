<?php

namespace Rhymix\Modules\Sociallogin\Models;

use Rhymix\Framework\Cache;
use Rhymix\Framework\DB;
use Rhymix\Modules\Sociallogin\Base;

/**
 * 관리자 대시보드의 통계와 운영 상태 점검
 *
 * DB에서 집계한 숫자만 캐시하고, 서비스 이름과 사용 여부처럼 설정에 따라 바뀌는 값은 항상 현재 설정으로 계산
 */
class Dashboard extends Base
{
	/**
	 * 조회 기간 (초)
	 */
	public const PERIODS = ['24h' => 86400, '7d' => 604800, '30d' => 2592000];
	public const DEFAULT_PERIOD = '7d';

	/**
	 * 추이 차트의 막대 수와 가로축 이름을 표시하는 간격. 24h는 한 시간, 나머지는 하루가 막대 하나
	 */
	protected const TIMELINE = ['24h' => [24, 3], '7d' => [7, 1], '30d' => [30, 5]];

	/**
	 * 집계 결과의 캐시 유지 시간 (초). 사이트의 캐시가 꺼져 있으면 매번 집계
	 */
	public const CACHE_TTL = 300;

	/**
	 * 캐시에 저장하는 값의 구조. 구조를 바꾸면 CACHE_VERSION을 올려 이전 값을 사용하지 않도록 함
	 */
	protected const CACHE_VERSION = 1;
	protected const CACHE_FIELDS = [
		'members' => ['service' => 'string', 'member_count' => 'integer', 'signup_count' => 'integer'],
		'timeline' => ['hour' => 'string|NULL', 'date' => 'string', 'success' => 'integer', 'cancel' => 'integer', 'error' => 'integer'],
		'services' => ['success' => 'integer', 'cancel' => 'integer', 'error' => 'integer'],
		'top_errors' => ['service' => 'string|NULL', 'result' => 'string', 'error_code' => 'string', 'count' => 'integer'],
	];

	/**
	 * 차트에서 1건 이상인 결과의 최소 높이. 기록이 많은 날에도 적은 수의 오류가 보이도록 함
	 */
	protected const MIN_BAR_HEIGHT = 1.5;

	/**
	 * 오류율 경고 기준. 시도가 적은 서비스에서 한두 번의 오류로 경고하지 않도록 오류 건수와 비율(%)을 모두 넘어야 함
	 */
	public const ERROR_MIN_COUNT = 3;
	public const ERROR_RATE_WARNING = 10.0;
	public const ERROR_RATE_DANGER = 30.0;

	/**
	 * 인증 기록의 권장 보관 기간 (일)
	 */
	public const RECOMMENDED_RETENTION = 30;

	/**
	 * 인증을 마친 결과로 집계하는 분류
	 */
	protected const AUTH_CATEGORIES = ['login', 'register', 'recheck'];

	protected static function _getCacheKey(string $period): string
	{
		return 'sociallogin:dashboard:v' . self::CACHE_VERSION . ':' . $period;
	}

	public static function clearCache(): void
	{
		foreach (array_keys(self::PERIODS) as $period)
		{
			Cache::delete(self::_getCacheKey($period));
		}
	}

	/**
	 * 선택한 기간의 통계
	 *
	 * @param array $service_list Service::getList()의 결과
	 */
	public static function getSummary(string $period, array $service_list): object
	{
		$stats = self::_getStats($period);
		$retention_days = intval(self::getConfig()->delete_auto_log_record);
		$completed_count = $stats->success_count + $stats->cancel_count + $stats->error_count;
		$total_members = array_sum(array_column($stats->members, 'member_count'));
		$signup_count = array_sum(array_column($stats->members, 'signup_count'));
		$drop_count = max(0, $stats->auth_requests - $stats->callback_count);

		return (object)[
			'period' => $period,
			// 차트와 같은 시간대로 표시
			'generated_at' => (new \DateTimeImmutable('@' . $stats->generated_at))->setTimezone(self::_getTimezone())->format('Y-m-d H:i'),
			'total_members' => $total_members,
			'new_members' => $stats->new_members,
			'auth_requests' => $stats->auth_requests,
			'success_count' => $stats->success_count,
			'cancel_count' => $stats->cancel_count,
			'error_count' => $stats->error_count,
			'completed_count' => $completed_count,
			'success_rate' => $completed_count ? self::_getRate($stats->success_count, $completed_count) : null,
			'drop_count' => $drop_count,
			'drop_rate' => $stats->auth_requests ? self::_getRate($drop_count, $stats->auth_requests) : null,
			'timeline' => self::_getTimelineChart($period, $stats->timeline ?? []),
			'services' => self::_getServiceHealth($stats->services, $service_list),
			'top_errors' => array_map(fn($item) => (object)($item + ['title' => $item['service'] === null ? '-' : self::getServiceName($item['service'])]), $stats->top_errors),
			'members' => array_map(fn($item) => (object)($item + ['title' => self::getServiceName($item['service']), 'share' => self::_getRate($item['member_count'], $total_members)]), $stats->members),
			'signup_count' => $signup_count,
			'signup_rate' => self::_getRate($signup_count, $total_members),
			'linked_count' => $total_members - $signup_count,
			'linked_rate' => self::_getRate($total_members - $signup_count, $total_members),
			// 자동삭제 때문에 선택한 기간의 기록이 모두 남아 있지 않은 경우의 보관 기간. 그렇지 않으면 0
			'limited_days' => self::PERIODS[$period] > $retention_days * 86400 ? $retention_days : 0,
		];
	}

	/**
	 * 운영 상태 점검. state는 ok, neutral, warning, danger 중 하나
	 *
	 * 점검 목록에는 항목마다 한 줄씩 표시하고, 서비스별 문제와 Google One Tap처럼 목록에 없는 문제는 경고에 따로 표시.
	 * 예전 인증 기록 테이블과 애플 키 파일은 화면 위에 전용 안내가 있으므로 제외
	 *
	 * @param array $services getSummary()의 services
	 * @param int $unneeded_data_count 더 이상 사용하지 않는 정보가 남아 있는 연결의 수
	 * @return object checks: 점검 목록, warnings: 확인이 필요한 항목
	 */
	public static function getChecks(array $services, int $unneeded_data_count): object
	{
		$config = self::getConfig();
		$retention_days = intval($config->delete_auto_log_record);
		$setting_url = getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminSetting');
		$create = fn(string $name, string $state, string $message, string $url = '') => (object)['name' => $name, 'title' => lang('sociallogin.dashboard_check_' . $name), 'state' => $state, 'message' => $message, 'url' => $url];

		$service_issues = [];
		foreach ($services as $item)
		{
			if ($item->is_enabled && !$item->is_configured)
			{
				$service_issues[] = $create('service', 'danger', sprintf(lang('sociallogin.dashboard_service_needs_key'), $item->title), $item->form_url);
			}
			// 삭제했거나 키가 없는 서비스는 테스트할 수 없으므로 인증 기록으로 이동
			if ($item->status === 'warning' || $item->status === 'danger')
			{
				$service_issues[] = $create('service', $item->status, sprintf(lang('sociallogin.dashboard_service_errors'), $item->title, $item->error_pct, number_format($item->error)), $item->test_url ?: $item->log_url);
			}
		}

		$is_sns_login = ($config->sns_login ?? '') === 'Y';
		$is_retention_ok = $retention_days > 0 && $retention_days <= self::RECOMMENDED_RETENTION;
		$queue_state = config('queue.enabled') ? 'on' : ($retention_days > 0 ? 'off' : 'unneeded');
		$checks = [
			$create('sns_login', $is_sns_login ? 'ok' : 'danger', lang('sociallogin.dashboard_sns_login_' . ($is_sns_login ? 'on' : 'off')), $is_sns_login ? '' : $setting_url),
			match (count($service_issues))
			{
				0 => $create('service', 'ok', lang('sociallogin.dashboard_service_ok')),
				1 => $service_issues[0],
				default => $create('service', in_array('danger', array_column($service_issues, 'state'), true) ? 'danger' : 'warning', sprintf(lang('sociallogin.dashboard_service_issues'), count($service_issues)), getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminSettingApi')),
			},
			$create('retention', $is_retention_ok ? 'ok' : 'warning', $retention_days > 0 ? sprintf(lang('sociallogin.dashboard_retention_' . ($is_retention_ok ? 'ok' : 'long')), $retention_days) : lang('sociallogin.dashboard_retention_off'), $is_retention_ok ? '' : $setting_url),
			$create('queue', ['on' => 'ok', 'off' => 'warning', 'unneeded' => 'neutral'][$queue_state], lang('sociallogin.dashboard_queue_' . $queue_state), $queue_state === 'off' ? getNotEncodedUrl('', 'module', 'admin', 'act', 'dispAdminConfigQueue') : ''),
			$create('unneeded_data', $unneeded_data_count ? 'warning' : 'ok', $unneeded_data_count ? sprintf(lang('sociallogin.unneeded_data_count'), number_format($unneeded_data_count)) : lang('sociallogin.dashboard_unneeded_data_ok'), $unneeded_data_count ? $setting_url : ''),
		];

		$warnings = array_merge($service_issues, array_filter($checks, fn($item) => $item->name !== 'service' && in_array($item->state, ['warning', 'danger'], true)));
		if ($config->use_google_one_tap === 'Y' && !in_array('google', $config->sns_services, true))
		{
			$warnings[] = $create('one_tap', 'warning', lang('sociallogin.dashboard_one_tap_suspended'), $setting_url);
		}

		return (object)['checks' => $checks, 'warnings' => $warnings];
	}

	protected static function _getRate(int $count, int $total): float
	{
		return $total ? round($count / $total * 100, 1) : 0.0;
	}

	/**
	 * DB에서 집계한 숫자. 5분 동안 캐시
	 */
	protected static function _getStats(string $period): object
	{
		$stats = (object)[
			'generated_at' => time(),
			'new_members' => 0,
			'members' => [],
			'auth_requests' => 0,
			'callback_count' => 0,
			'success_count' => 0,
			'cancel_count' => 0,
			'error_count' => 0,
			'timeline' => [],
			'services' => [],
			'top_errors' => [],
		];

		$cached = Cache::get(self::_getCacheKey($period));
		if (self::_isValidCache($cached, $stats))
		{
			return $cached;
		}

		// 지표와 차트의 합계가 같도록 모두 차트의 첫 구간부터 집계.
		// 연결 정보의 regdate는 YmdHis 형식의 문자열이고, 인증 기록의 regdate는 datetime
		$start = self::_getStartTime($period);
		$since = $start->getTimestamp();
		$stats->new_members = intval(self::_query('sociallogin.getDashboardNewMemberCount', ['regdate_more' => date('YmdHis', $since)])[0]->cnt ?? 0);
		$stats->members = array_map(fn($row) => ['service' => $row->service, 'member_count' => intval($row->member_count), 'signup_count' => intval($row->signup_count)], self::_query('sociallogin.getDashboardMemberLinkage'));
		usort($stats->members, fn($a, $b) => [$b['member_count'], $a['service']] <=> [$a['member_count'], $b['service']]);

		// 모듈을 업데이트하기 전에는 인증 기록 테이블이 없음. 업데이트하면 바로 표시되도록 캐시하지 않음
		if (!DB::getInstance()->isTableExists('sociallogin_logs'))
		{
			return $stats;
		}

		foreach (self::_query('sociallogin.getDashboardLogSummary', ['regdate_more' => date('Y-m-d H:i:s', $since)]) as $row)
		{
			$count = intval($row->cnt);
			if ($row->category === 'auth_request')
			{
				$stats->auth_requests += $count;
			}
			// Google One Tap은 인증 요청을 기록하지 않으므로, 이탈은 인증 요청에서 시작하는 콜백하고만 비교
			elseif ($row->act === 'procSocialloginCallback')
			{
				$stats->callback_count += $count;
			}

			if (in_array($row->category, self::AUTH_CATEGORIES, true) && in_array($row->result, [self::RESULT_SUCCESS, self::RESULT_CANCEL, self::RESULT_ERROR], true))
			{
				$stats->{$row->result . '_count'} += $count;
				if ($row->service !== null)
				{
					$stats->services[$row->service] ??= [self::RESULT_SUCCESS => 0, self::RESULT_CANCEL => 0, self::RESULT_ERROR => 0];
					$stats->services[$row->service][$row->result] += $count;
				}
			}
		}

		$stats->top_errors = array_map(fn($row) => ['service' => $row->service, 'result' => $row->result, 'error_code' => $row->error_code, 'count' => intval($row->cnt)], self::_query('sociallogin.getDashboardErrorTop', [
			'regdate_more' => date('Y-m-d H:i:s', $since),
			'result' => [self::RESULT_ERROR, self::RESULT_CANCEL],
		]));

		$stats->timeline = self::_getTimeline($period, $start);

		Cache::set(self::_getCacheKey($period), $stats, self::CACHE_TTL);
		return $stats;
	}

	/**
	 * 캐시에서 읽은 값의 항목과 형식이 모두 맞는지 확인. 이전 버전에서 저장했거나 손상된 값이면 다시 집계해야 함
	 *
	 * @param mixed $cached
	 * @param object $default 모든 항목이 있는 기본값
	 */
	protected static function _isValidCache($cached, object $default): bool
	{
		if (!is_object($cached) || array_map('gettype', get_object_vars($cached)) != array_map('gettype', get_object_vars($default)))
		{
			return false;
		}

		foreach (self::CACHE_FIELDS as $name => $fields)
		{
			foreach ($cached->$name as $item)
			{
				foreach ($fields as $field => $types)
				{
					if (!is_array($item) || !array_key_exists($field, $item) || !in_array(gettype($item[$field]), explode('|', $types), true))
					{
						return false;
					}
				}
			}
		}
		return true;
	}

	/**
	 * 사이트의 기본 시간대. 캐시를 함께 사용하므로 관리자마다 다른 시간대는 사용하지 않음
	 */
	protected static function _getTimezone(): \DateTimeZone
	{
		return new \DateTimeZone(config('locale.default_timezone') ?: date_default_timezone_get());
	}

	/**
	 * 집계를 시작하는 시각. 24h는 23시간 전의 정각, 나머지는 첫날의 0시 (사이트의 기본 시간대)
	 */
	protected static function _getStartTime(string $period): \DateTimeImmutable
	{
		$now = (new \DateTimeImmutable('@' . time()))->setTimezone(self::_getTimezone());
		return $period === '24h' ? $now->setTime(intval($now->format('G')), 0)->modify('-23 hour') : $now->setTime(0, 0)->modify('-' . (self::TIMELINE[$period][0] - 1) . ' day');
	}

	/**
	 * 시간대별 또는 날짜별 인증 결과. 기록이 없는 구간도 0으로 채워 오래된 순서로 반환
	 *
	 * 기록은 내부 시간대로 저장되므로 15분 단위로 집계한 뒤 사이트의 기본 시간대에 맞춰 구간을 나눔 (시간대의 차이는 모두 15분의 배수)
	 */
	protected static function _getTimeline(string $period, \DateTimeImmutable $start): array
	{
		// 서머타임이 끝날 때 같은 시각이 두 번 나오므로 시간대 차이까지 포함하여 구분
		[$unit, $key_format] = $period === '24h' ? ['hour', 'Y-m-d H O'] : ['day', 'Y-m-d'];

		$timeline = [];
		for ($i = 0; $i < self::TIMELINE[$period][0]; $i++)
		{
			$time = $start->modify("+{$i} {$unit}");
			$timeline[$time->format($key_format)] = [
				'hour' => $unit === 'hour' ? $time->format('G') : null,
				'date' => $time->format('Y-m-d'),
				self::RESULT_SUCCESS => 0,
				self::RESULT_CANCEL => 0,
				self::RESULT_ERROR => 0,
			];
		}

		foreach (self::_query('sociallogin.getDashboardTimeline', [
			'regdate_more' => date('Y-m-d H:i:s', $start->getTimestamp()),
			'category' => self::AUTH_CATEGORIES,
			'result' => [self::RESULT_SUCCESS, self::RESULT_CANCEL, self::RESULT_ERROR],
		]) as $row)
		{
			$key = $start->setTimestamp(strtotime($row->hour . ':00:00') + intval($row->quarter) * 900)->format($key_format);
			if (isset($timeline[$key]))
			{
				$timeline[$key][$row->result] += intval($row->cnt);
			}
		}
		return array_values($timeline);
	}

	/**
	 * 추이 차트를 그리는 데 필요한 값. 막대 하나의 너비는 10, 전체 높이는 100
	 */
	protected static function _getTimelineChart(string $period, array $timeline): object
	{
		$totals = array_map(fn($item) => $item[self::RESULT_SUCCESS] + $item[self::RESULT_CANCEL] + $item[self::RESULT_ERROR], $timeline);
		$highest = $totals ? max($totals) : 0;

		// 세로축의 최댓값과 중간값이 읽기 쉬운 정수가 되도록 2, 4, 6, 8, 10의 배수로 올림
		$unit = $highest > 0 ? 2 * 10 ** (strlen(strval($highest)) - 1) : 2;
		$max = max(1, intval(ceil($highest / $unit))) * $unit;

		$bars = [];
		foreach ($timeline as $i => $item)
		{
			$heights = [];
			foreach ([self::RESULT_SUCCESS, self::RESULT_CANCEL, self::RESULT_ERROR] as $result)
			{
				if ($item[$result])
				{
					$heights[$result] = max(self::MIN_BAR_HEIGHT, round($item[$result] / $max * 100, 2));
				}
			}
			// 최소 높이 때문에 차트를 넘으면 가장 높은 부분을 그만큼 줄임
			if (array_sum($heights) > 100)
			{
				$heights[array_search(max($heights), $heights, true)] -= array_sum($heights) - 100;
			}

			$y = 100;
			$segments = [];
			foreach ($heights as $result => $height)
			{
				$y = max(0.0, round($y - $height, 2));
				$segments[] = (object)['result' => $result, 'y' => $y, 'height' => round($height, 2)];
			}

			$label = $item['hour'] === null ? substr(strtr($item['date'], '-', '/'), 5) : sprintf(lang('sociallogin.dashboard_hour'), $item['hour']);
			$bars[] = (object)[
				'x' => $i * 10,
				'label' => $label,
				// 가장 최근 구간부터 일정한 간격으로 표시
				'is_labeled' => (count($timeline) - 1 - $i) % self::TIMELINE[$period][1] === 0,
				'title' => ($item['hour'] === null ? $item['date'] : $item['date'] . ' ' . $label) . "\n" . sprintf(lang('sociallogin.dashboard_timeline_counts'), number_format($item[self::RESULT_SUCCESS]), number_format($item[self::RESULT_CANCEL]), number_format($item[self::RESULT_ERROR])),
				'success' => $item[self::RESULT_SUCCESS],
				'cancel' => $item[self::RESULT_CANCEL],
				'error' => $item[self::RESULT_ERROR],
				'segments' => $segments,
			];
		}
		return (object)['total' => array_sum($totals), 'max' => $max, 'width' => count($bars) * 10, 'bars' => $bars];
	}

	protected static function _query(string $query_id, array $args = []): array
	{
		$output = executeQueryArray($query_id, $args);
		if (!$output->toBool())
		{
			throw new \Rhymix\Framework\Exceptions\QueryError($output->getMessage());
		}
		return array_values($output->data ?: []);
	}

	/**
	 * 서비스별 인증 결과. 추가된 서비스를 먼저 표시하고, 삭제했지만 기간 안에 기록이 있는 서비스도 포함
	 */
	protected static function _getServiceHealth(array $counts, array $service_list): array
	{
		$services = [];
		foreach (array_unique(array_merge(array_keys($service_list), array_keys($counts))) as $service)
		{
			$service = strval($service);
			$count = $counts[$service] ?? [self::RESULT_SUCCESS => 0, self::RESULT_CANCEL => 0, self::RESULT_ERROR => 0];
			$total = array_sum($count);
			$error_pct = self::_getRate($count[self::RESULT_ERROR], $total);
			$item = $service_list[$service] ?? null;
			$services[$service] = (object)[
				'service' => $service,
				'title' => $item->title ?? self::getServiceName($service),
				'is_registered' => $item !== null,
				'is_enabled' => $item->is_enabled ?? false,
				'is_configured' => $item->is_configured ?? false,
				'success' => $count[self::RESULT_SUCCESS],
				'cancel' => $count[self::RESULT_CANCEL],
				'error' => $count[self::RESULT_ERROR],
				'total' => $total,
				'ok_pct' => self::_getRate($count[self::RESULT_SUCCESS], $total),
				'cancel_pct' => self::_getRate($count[self::RESULT_CANCEL], $total),
				'error_pct' => $error_pct,
				'status' => match (true)
				{
					$total === 0 => 'idle',
					$count[self::RESULT_ERROR] < self::ERROR_MIN_COUNT || $error_pct < self::ERROR_RATE_WARNING => 'normal',
					$error_pct < self::ERROR_RATE_DANGER => 'warning',
					default => 'danger',
				},
				'form_url' => $item ? getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminServiceForm', 'service', $service) : '',
				'test_url' => $item && $item->is_configured ? getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminServiceTest', 'service', $service) : '',
				'log_url' => $total ? getNotEncodedUrl('', 'module', 'admin', 'act', 'dispSocialloginAdminLogRecord', 'search_service', $service) : '',
			];
		}
		return $services;
	}
}
