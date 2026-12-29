@include('_header')

<div class="sl-admin">
	@include('_legacy_log_notice')
	@include('_apple_file_notice')
	@include('_setup_guide')

	<div class="sla-title">
		<div>
			<h2>{{ $lang->service_setting }}</h2>
			<p>{{ $lang->about_service_setting }} <a href="{{ $manual_index_url }}" target="_blank" rel="noopener noreferrer">{{ $lang->cmd_open_manual_index }}</a></p>
		</div>
		@if ($service_list)
			<button type="button" class="sla-btn is-primary" data-dialog="service_picker">{{ $lang->cmd_add_service }}</button>
		@endif
	</div>

	@if ($service_list)
		<ul class="sla-services">
			@foreach ($service_list as $key => $item)
				<li class="sla-card sla-service">
					{{-- 끈 스위치는 전송되지 않으므로, 화면에 표시된 서비스를 함께 전송 --}}
					<input type="hidden" name="listed_services[]" value="{{ $key }}" form="service_usage" />
					@include('_icon', ['service' => $key])
					<div class="sla-service-text">
						<strong>{{ $item->title }}</strong>
						<p>
							@if ($item->is_oidc)
								<span>OpenID Connect</span>
							@endif
							<span>{{ sprintf($lang->service_member_count, number_format($item->member_count)) }}</span>
							@if (!$item->is_configured)
								<span class="sla-badge">{{ $lang->service_needs_key }}</span>
							@endif
						</p>
					</div>
					<label class="sla-service-toggle">
						<span data-state data-on="{{ $lang->service_enabled }}" data-off="{{ $lang->service_disabled }}">{{ $item->is_enabled ? $lang->service_enabled : $lang->service_disabled }}</span>
						<span class="sla-switch">
							<input type="checkbox" role="switch" name="services[{{ $key }}]" value="Y" form="service_usage" aria-label="{{ sprintf($lang->service_toggle, $item->title) }}" autocomplete="off" @checked($item->is_enabled) />
							<i aria-hidden="true"></i>
						</span>
					</label>
					<div class="sla-service-actions">
						@if ($item->is_configured)
							<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminServiceTest', 'service' => $key])" class="sla-btn" data-service-test aria-label="{{ $item->title }} {{ $lang->service_step_test }}">{{ $lang->cmd_test }}</a>
						@endif
						<a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminServiceForm', 'service' => $key])" class="sla-btn" aria-label="{{ $item->title }} {{ $lang->cmd_modify }}">{{ $lang->cmd_modify }}</a>
						<form action="./" method="post" data-confirm="{{ sprintf($lang->confirm_delete_service, $item->title) }}{{ $item->member_count ? "\n" . sprintf($lang->confirm_delete_service_members, number_format($item->member_count)) : '' }}">
							<input type="hidden" name="module" value="sociallogin" />
							<input type="hidden" name="act" value="procSocialloginAdminDeleteService" />
							<input type="hidden" name="service" value="{{ $key }}" />
							<button type="submit" class="sla-btn is-danger" aria-label="{{ $item->title }} {{ $lang->cmd_delete }}">{{ $lang->cmd_delete }}</button>
						</form>
					</div>
				</li>
			@endforeach
		</ul>

		{{-- 목록 안에 삭제 폼이 있어 폼을 중첩할 수 없으므로, 스위치는 form 속성으로 연결 --}}
		<form action="./" method="post" id="service_usage" data-unsaved="N">
			<input type="hidden" name="module" value="sociallogin" />
			<input type="hidden" name="act" value="procSocialloginAdminSaveServiceUsage" />
			<p class="sla-alert is-error" role="alert" id="service_error" data-failed="{{ $lang->msg_service_request_failed }}" hidden></p>
			<div class="sla-actions is-sticky">
				@include('_unsaved_notice')
				<span><button type="submit" class="sla-btn is-primary">{{ $lang->cmd_save }}</button></span>
			</div>
		</form>
	@else
		<div class="sla-card sla-empty">
			<h3>{{ $lang->no_services }}</h3>
			<p>{{ $lang->about_no_services }}</p>
			<button type="button" class="sla-btn is-primary" data-dialog="service_picker">{{ $lang->cmd_add_service }}</button>
		</div>
	@endif

	<dialog id="service_picker" class="sla-dialog" aria-labelledby="service_picker_title">
		<div class="sla-dialog-head">
			<div>
				<h2 id="service_picker_title">{{ $lang->select_service }}</h2>
				<p>{{ $lang->about_select_service }}</p>
			</div>
			<button type="button" class="sla-btn is-text" data-dialog-close>{{ $lang->cmd_close }}</button>
		</div>
		<ul class="sla-choices">
			@foreach ($service_choices as $key => $item)
				<li>
					@if ($item->is_added)
						<span class="sla-choice is-added">
							@include('_icon', ['service' => $key])
							<strong>{{ $item->title }}</strong>
							<small>{{ $lang->service_added }}</small>
						</span>
					@else
						<a class="sla-choice" href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminServiceForm', 'service' => $key])">
							@include('_icon', ['service' => $key])
							<strong>{{ $item->title }}</strong>
						</a>
					@endif
				</li>
			@endforeach
			<li>
				<a class="sla-choice" href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminServiceForm', 'service' => \Rhymix\Modules\Sociallogin\Models\Service::NEW_OIDC])">
					@include('_icon', ['service' => ''])
					<strong>OpenID Connect</strong>
					<small>{{ $lang->about_service_oidc }}</small>
				</a>
			</li>
		</ul>
	</dialog>
</div>
