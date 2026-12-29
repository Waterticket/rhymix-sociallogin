@include('_header')

<div class="sl-admin">
	@include('_legacy_log_notice')
	@include('_apple_file_notice')
	@include('_setup_guide')

	<div class="sla-title sla-dash-head">
		<div>
			<h2>{{ $lang->cmd_dashboard }}</h2>
			<p>{{ sprintf($lang->dashboard_generated_at, $summary->generated_at) }}@if ($summary->limited_days) · {{ sprintf($lang->dashboard_limited_days, $summary->limited_days) }}@endif</p>
		</div>
		<div class="sla-dash-tools">
			<nav class="sla-periods" aria-label="{{ $lang->dashboard_period }}">
				@foreach ($period_list as $val)
					<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminDashboard', 'period' => $val])" @if ($val === $summary->period) class="is-active" aria-current="true" @endif>{{ lang('sociallogin.dashboard_period_' . $val) }}</a>
				@endforeach
			</nav>
			<form action="./" method="post">
				<input type="hidden" name="module" value="sociallogin" />
				<input type="hidden" name="act" value="procSocialloginAdminRefreshDashboard" />
				<input type="hidden" name="period" value="{{ $summary->period }}" />
				<button type="submit" class="sla-btn">{{ $lang->cmd_refresh_dashboard }}</button>
			</form>
		</div>
	</div>

	@if ($warnings)
		<section class="sla-card sla-notice sla-dash-warnings" aria-labelledby="dashboard_warnings">
			<h3 id="dashboard_warnings">{{ sprintf($lang->dashboard_warnings, count($warnings)) }}</h3>
			<ul>
				@foreach ($warnings as $item)
					<li>
						<span>{{ $item->message }}</span>
						@if ($item->url)
							<a href="{{ $item->url }}" aria-label="{{ $item->title }} {{ $lang->dashboard_go }}">{{ $lang->dashboard_go }}</a>
						@endif
					</li>
				@endforeach
			</ul>
		</section>
	@endif

	<dl class="sla-kpis">
		<div class="sla-card">
			<dt>{{ $lang->dashboard_total_members }}</dt>
			<dd>{{ number_format($summary->total_members) }}</dd>
			<dd>{{ sprintf($lang->dashboard_new_members, number_format($summary->new_members)) }}</dd>
		</div>
		<div class="sla-card">
			<dt>{{ $lang->dashboard_auth_requests }}</dt>
			<dd>{{ number_format($summary->auth_requests) }}</dd>
			<dd title="{{ $lang->about_dashboard_drop }}">{{ $summary->drop_rate === null ? $lang->dashboard_no_requests : sprintf($lang->dashboard_drop, $summary->drop_rate, number_format($summary->drop_count)) }}</dd>
		</div>
		<div class="sla-card">
			<dt>{{ $lang->dashboard_success_rate }}</dt>
			<dd>{{ $summary->success_rate === null ? '-' : $summary->success_rate . '%' }}</dd>
			<dd>{{ sprintf($lang->dashboard_completed, number_format($summary->completed_count), number_format($summary->success_count)) }}</dd>
		</div>
		<div class="sla-card">
			<dt>{{ $lang->dashboard_errors }}</dt>
			<dd>{{ number_format($summary->error_count) }}</dd>
			<dd>{{ sprintf($lang->dashboard_cancels, number_format($summary->cancel_count)) }}</dd>
		</div>
	</dl>

	<section class="sla-card sla-timeline" aria-labelledby="dashboard_timeline">
		<div class="sla-timeline-head">
			<h3 id="dashboard_timeline">{{ $lang->dashboard_timeline }}</h3>
			@if ($summary->timeline->total)
				<ul>
					<li class="is-success">{{ $lang->log_result_success }}</li>
					<li class="is-cancel">{{ $lang->log_result_cancel }}</li>
					<li class="is-error">{{ $lang->log_result_error }}</li>
				</ul>
			@endif
		</div>
		@if ($summary->timeline->total)
			<div class="sla-timeline-plot">
				<div class="sla-timeline-y" aria-hidden="true">
					<span>{{ number_format($summary->timeline->max) }}</span>
					<span>{{ number_format($summary->timeline->max / 2) }}</span>
					<span>0</span>
				</div>
				<svg viewBox="0 0 {{ $summary->timeline->width }} 100" preserveAspectRatio="none" role="img" aria-labelledby="dashboard_timeline">
					@foreach ([0, 50, 100] as $y)
						<line x1="0" y1="{{ $y }}" x2="{{ $summary->timeline->width }}" y2="{{ $y }}" />
					@endforeach
					@foreach ($summary->timeline->bars as $bar)
						<g>
							<title>{{ $bar->title }}</title>
							<rect class="is-area" x="{{ $bar->x }}" y="0" width="10" height="100" />
							@foreach ($bar->segments as $segment)
								<rect class="is-{{ $segment->result }}" x="{{ $bar->x + 2 }}" y="{{ $segment->y }}" width="6" height="{{ $segment->height }}" />
							@endforeach
						</g>
					@endforeach
				</svg>
				<div class="sla-timeline-x" aria-hidden="true">
					@foreach ($summary->timeline->bars as $bar)
						<span>{{ $bar->is_labeled ? $bar->label : '' }}</span>
					@endforeach
				</div>
			</div>
		@else
			<p class="sla-dash-empty">{{ $lang->dashboard_timeline_empty }}</p>
		@endif
	</section>

	<div class="sla-dash-grid is-main">
		<section class="sla-card" aria-labelledby="dashboard_services">
			<h3 id="dashboard_services">{{ $lang->dashboard_services }}</h3>
			@if ($summary->services)
				<div class="sla-table">
					<table>
						<thead>
							<tr>
								<th scope="col">{{ $lang->sns_service }}</th>
								<th scope="col">{{ $lang->log_result }}</th>
								<th scope="col">{{ $lang->cmd_status }}</th>
								<th scope="col"><span class="sla-sr-only">{{ $lang->dashboard_go }}</span></th>
							</tr>
						</thead>
						<tbody>
							@foreach ($summary->services as $item)
								<tr>
									<td>
										<strong>{{ $item->title }}</strong>
										@if (!$item->is_registered)
											<small>{{ $lang->dashboard_service_deleted }}</small>
										@elseif (!$item->is_enabled)
											<small>{{ $lang->service_disabled }}</small>
										@elseif (!$item->is_configured)
											<small>{{ $lang->service_needs_key }}</small>
										@endif
									</td>
									<td class="is-wide">
										<svg class="sla-bar" viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true">
											<rect class="is-success" x="0" y="0" width="{{ $item->ok_pct }}" height="8" />
											<rect class="is-cancel" x="{{ $item->ok_pct }}" y="0" width="{{ $item->cancel_pct }}" height="8" />
											<rect class="is-error" x="{{ $item->ok_pct + $item->cancel_pct }}" y="0" width="{{ $item->error_pct }}" height="8" />
										</svg>
										<small>{{ $item->total ? sprintf($lang->dashboard_service_counts, number_format($item->success), number_format($item->cancel), number_format($item->error), $item->error_pct) : $lang->dashboard_service_no_logs }}</small>
									</td>
									<td><span class="sla-badge {{ ['normal' => 'is-success', 'warning' => '', 'danger' => 'is-danger', 'idle' => 'is-neutral'][$item->status] }}">{{ lang('sociallogin.dashboard_status_' . $item->status) }}</span></td>
									<td>
										@if ($item->test_url)
											<a href="{{ $item->test_url }}" class="sla-btn is-small" aria-label="{{ $item->title }} {{ $lang->service_step_test }}">{{ $lang->cmd_test }}</a>
										@endif
										@if ($item->log_url)
											<a href="{{ $item->log_url }}" class="sla-btn is-small" aria-label="{{ $item->title }} {{ $lang->dashboard_logs }}">{{ $lang->dashboard_logs }}</a>
										@endif
									</td>
								</tr>
							@endforeach
						</tbody>
					</table>
				</div>
			@else
				<p class="sla-dash-empty">{{ $lang->no_services }} <a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminSettingApi'])">{{ $lang->cmd_add_service }}</a></p>
			@endif
		</section>

		<section class="sla-card" aria-labelledby="dashboard_top_errors">
			<h3 id="dashboard_top_errors">{{ $lang->dashboard_top_errors }}</h3>
			@if ($summary->top_errors)
				<ol class="sla-dash-list">
					@foreach ($summary->top_errors as $item)
						<li>
							<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminLogRecord', 'search_service' => $item->service, 'search_result' => $item->result])">
								<span>
									<strong>{{ $item->error_code }}</strong>
									<small>{{ $item->title }}</small>
								</span>
								<span class="sla-badge {{ $item->result === 'error' ? 'is-danger' : 'is-neutral' }}">{{ lang('sociallogin.log_result_' . $item->result) }}</span>
								<b>{{ sprintf($lang->dashboard_count, number_format($item->count)) }}</b>
							</a>
						</li>
					@endforeach
				</ol>
			@else
				<p class="sla-dash-empty">{{ $lang->dashboard_no_errors }}</p>
			@endif
		</section>
	</div>

	<div class="sla-dash-grid">
		<section class="sla-card" aria-labelledby="dashboard_members">
			<h3 id="dashboard_members">{{ $lang->dashboard_members }}</h3>
			@if ($summary->members)
				<ul class="sla-dash-list">
					@foreach ($summary->members as $item)
						<li>
							<p><strong>{{ $item->title }}</strong> <span>{{ sprintf($lang->dashboard_member_share, number_format($item->member_count), $item->share) }}</span></p>
							<svg class="sla-bar" viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true"><rect x="0" y="0" width="{{ $item->share }}" height="8" /></svg>
						</li>
					@endforeach
				</ul>
				<p class="sla-dash-note">{{ sprintf($lang->dashboard_signup_ratio, number_format($summary->signup_count), $summary->signup_rate, number_format($summary->linked_count), $summary->linked_rate) }}</p>
			@else
				<p class="sla-dash-empty">{{ $lang->dashboard_no_members }}</p>
			@endif
		</section>

		<section class="sla-card" aria-labelledby="dashboard_checks">
			<h3 id="dashboard_checks">{{ $lang->dashboard_checks }}</h3>
			<ul class="sla-dash-list">
				@foreach ($checks as $item)
					<li class="sla-dash-check">
						<div>
							<strong>{{ $item->title }}</strong>
							<small>{{ $item->message }}</small>
						</div>
						@if ($item->url)
							<a href="{{ $item->url }}" class="sla-btn is-small" aria-label="{{ $item->title }} {{ $lang->dashboard_go }}">{{ $lang->dashboard_go }}</a>
						@endif
						<span class="sla-badge {{ ['ok' => 'is-success', 'neutral' => 'is-neutral', 'warning' => '', 'danger' => 'is-danger'][$item->state] }}">{{ lang('sociallogin.dashboard_state_' . $item->state) }}</span>
					</li>
				@endforeach
			</ul>
		</section>
	</div>
</div>
