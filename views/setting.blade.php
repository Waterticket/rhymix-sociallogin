@include('_header')

<div class="sl-admin">
	@include('_apple_file_notice')

	{{-- 저장에 실패해 코어가 입력값을 복원한 경우에는 처음부터 저장되지 않은 상태로 표시 --}}
	<form action="./" method="post" data-unsaved="{{ empty($INPUT_ERROR) ? 'N' : 'Y' }}">
		<input type="hidden" name="module" value="sociallogin" />
		<input type="hidden" name="act" value="procSocialloginAdminSetting" />
		<input type="hidden" name="xe_validator_id" value="modules/sociallogin/views/setting/1" />

		<div class="sla-columns">
			<div>
				<section class="sla-card">
					<h2>{{ $lang->sns_login }}</h2>
					@include('_switch_field', ['name' => 'sns_login', 'title' => $lang->sns_login, 'description' => $lang->about_sns_login, 'value' => $config->sns_login ?? ''])
					@include('_switch_field', ['name' => 'default_login', 'title' => $lang->sns_default_login, 'description' => $lang->about_sns_default_login, 'value' => $config->default_login ?? ''])
					@include('_switch_field', ['name' => 'default_signup', 'title' => $lang->cmd_signup, 'description' => $lang->about_sns_default_signup, 'value' => $config->default_signup ?? ''])
					@include('_switch_field', ['name' => 'delete_member_forbid', 'title' => $lang->delete_member_forbid, 'description' => $lang->about_delete_member_forbid, 'value' => $config->delete_member_forbid ?? ''])
					@include('_switch_field', ['name' => 'verify_unverified_email', 'title' => $lang->verify_unverified_email, 'description' => $lang->about_verify_unverified_email . ($use_email_confirm ? '' : '<br /><strong>' . $lang->msg_email_confirm_disabled . '</strong>'), 'value' => $use_email_confirm ? $config->verify_unverified_email : 'N', 'disabled' => !$use_email_confirm])
					@foreach (['sns_follower_count'] as $name)
						<div class="sla-row">
							<div class="sla-row-text">
								<label for="{{ $name }}">{{ $lang->{$name} }}</label>
								<p id="{{ $name }}_help">{{ $lang->{'about_' . $name} }}</p>
							</div>
							<span class="sla-number"><input type="number" min="0" name="{{ $name }}" id="{{ $name }}" class="sla-input" value="{{ $config->{$name} ?: 0 }}" aria-describedby="{{ $name }}_help" /></span>
						</div>
					@endforeach
					@include('_switch_field', ['name' => 'sns_suspended_account', 'title' => $lang->sns_suspended_account, 'description' => $lang->about_sns_suspended_account . '<br />' . $lang->msg_twitter_suspended_api_paid, 'value' => $config->sns_suspended_account ?? ''])
					@include('_switch_field', ['name' => 'sns_keep_signed', 'title' => $lang->keep_signed, 'description' => $lang->about_sns_keep_signed, 'value' => $config->sns_keep_signed ?? ''])
					@include('_switch_field', ['name' => 'use_for_phone_auth', 'title' => $lang->use_for_phone_auth, 'description' => $lang->about_use_for_phone_auth, 'value' => $config->use_for_phone_auth ?? ''])
					@include('_switch_field', ['name' => 'use_google_one_tap', 'title' => $lang->use_google_one_tap, 'description' => $lang->about_use_google_one_tap . ($is_google_enabled ? '' : '<br /><strong>' . ($config->use_google_one_tap === 'Y' ? $lang->msg_google_one_tap_suspended : $lang->msg_google_one_tap_disabled) . '</strong>'), 'value' => $config->use_google_one_tap, 'disabled' => !$is_google_enabled && $config->use_google_one_tap !== 'Y'])
				</section>
			</div>
			<div>
				<section class="sla-card">
					<h2>{{ $lang->is_default }}</h2>
					<div class="sla-row">
						<div class="sla-row-text">
							<label for="delete_auto_log_record">{{ $lang->delete_auto_log_record }}</label>
							<p id="delete_auto_log_record_help">{{ $lang->about_delete_auto_log_record }}</p>
						</div>
						<span class="sla-number"><input type="number" min="0" name="delete_auto_log_record" id="delete_auto_log_record" class="sla-input" value="{{ $config->delete_auto_log_record ?: 0 }}" aria-describedby="delete_auto_log_record_help" /> {{ $lang->unit_day }}</span>
					</div>
					@if (!config('queue.enabled'))
						<p class="sla-notice">{!! sprintf($lang->msg_queue_recommended, getUrl('', 'module', 'admin', 'act', 'dispAdminConfigQueue')) !!}</p>
					@endif
					@include('_switch_field', ['name' => 'sns_profile', 'title' => $lang->sns_profile, 'description' => $lang->about_sns_profile, 'value' => $config->sns_profile ?? ''])
					@include('_switch_field', ['name' => 'sns_manage', 'title' => $lang->sns_manage, 'description' => $lang->about_sns_manage, 'value' => $config->sns_manage ?? ''])
				</section>

				<section class="sla-card">
					<h2>{{ $lang->cmd_set_design_info }}</h2>
					@foreach (['skin' => [$lang->skin, $skin_list, $config->skin], 'mskin' => [$lang->mobile_skin, $mskin_list, $config->mskin]] as $name => $item)
						<div class="sla-row">
							<div class="sla-row-text"><label for="{{ $name }}">{{ $item[0] }}</label></div>
							<select id="{{ $name }}" name="{{ $name }}" class="sla-input">
								@foreach ($item[1] as $key => $val)
									<option value="{{ $key }}" @selected($item[2] === $key)>{{ $val->title }} ({{ $key }})</option>
								@endforeach
							</select>
						</div>
					@endforeach
				</section>

				<section class="sla-card">
					<h2>{{ $lang->privacy_settings }}</h2>
					<div class="sla-field">
						<label for="privacy_policy_url">{{ $lang->privacy_policy_url }}</label>
						<input type="text" name="privacy_policy_url" id="privacy_policy_url" class="sla-input" value="{{ $config->privacy_policy_url|escape }}" placeholder="https://" aria-describedby="privacy_policy_url_help" />
						<p class="sla-help" id="privacy_policy_url_help">{{ $lang->about_privacy_policy_url }}</p>
					</div>
					@include('_switch_field', ['name' => 'store_token', 'title' => $lang->store_token, 'description' => $lang->cmd_store_token . '<br />' . $lang->about_store_token, 'value' => $config->store_token])
				</section>
			</div>
		</div>

		<div class="sla-actions is-sticky">
			@include('_unsaved_notice')
			<span><button type="submit" class="sla-btn is-primary">{{ $lang->cmd_save }}</button></span>
		</div>
	</form>

	@if ($unneeded_data_count)
		<form action="./" method="post" class="sla-card" data-confirm="{{ $lang->confirm_delete_unneeded_data }}">
			<input type="hidden" name="module" value="sociallogin" />
			<input type="hidden" name="act" value="procSocialloginAdminDeleteUnneededData" />
			<input type="hidden" name="xe_validator_id" value="modules/sociallogin/views/setting/1" />
			<h2>{{ $lang->unneeded_data }}</h2>
			<p>{{ $lang->about_unneeded_data }}</p>
			<p><strong>{{ sprintf($lang->unneeded_data_count, number_format($unneeded_data_count)) }}</strong></p>
			<label class="sla-check"><input type="checkbox" name="confirm_delete" value="Y" required /> {{ $lang->cmd_confirm_unneeded_data }}</label>
			<button type="submit" class="sla-btn is-danger">{{ $lang->cmd_delete_unneeded_data }}</button>
		</form>
	@endif
</div>
