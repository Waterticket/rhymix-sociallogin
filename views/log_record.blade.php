@include('_header')

<div class="sl-admin">
	@include('_legacy_log_notice')
	<div class="sla-toolbar">
		<form action="./" method="get" class="sla-search" no-error-return-url="true">
			<input type="hidden" name="module" value="admin" />
			<input type="hidden" name="act" value="{{ $act }}" />
			<select name="search_category" class="sla-input" aria-label="{{ $lang->category }}">
				<option value="">{{ $lang->category }}</option>
				@foreach ($category_list as $val)
					<option value="{{ $val }}" @selected(($search_category ?? '') === $val)>{{ lang($val) }}</option>
				@endforeach
			</select>
			<select name="search_service" class="sla-input" aria-label="{{ $lang->sns_service }}">
				<option value="">{{ $lang->sns_service }}</option>
				@foreach ($log_service_list as $val)
					<option value="{{ $val }}" @selected($search_service === $val)>{{ \Rhymix\Modules\Sociallogin\Base::getServiceName($val) }}</option>
				@endforeach
			</select>
			<select name="search_result" class="sla-input" aria-label="{{ $lang->log_result }}">
				<option value="">{{ $lang->log_result }}</option>
				@foreach ($log_result_list as $val)
					<option value="{{ $val }}" @selected($search_result === $val)>{{ lang('sociallogin.log_result_' . $val) }}</option>
				@endforeach
			</select>
			<select name="search_target" class="sla-input" aria-label="{{ $lang->search_target }}">
				@foreach ($search_option as $val)
					<option value="{{ $val }}" @selected(($search_target ?? '') === $val)>{{ lang($val) }}</option>
				@endforeach
			</select>
			<input type="search" name="search_keyword" class="sla-input" value="{{ $search_keyword }}" aria-label="{{ $lang->cmd_search }}" />
			<button class="sla-btn is-primary" type="submit">{{ $lang->cmd_search }}</button>
			@if (!empty($search_category) || !empty($search_service) || !empty($search_result) || !empty($search_keyword))
				<a class="sla-btn is-text" href="@url(['module' => 'admin', 'act' => $act])">{{ $lang->cmd_cancel }}</a>
			@endif
		</form>
		<form action="./" method="post" id="delete_log_form" data-confirm="{{ $lang->confirm_delete }}">
			<input type="hidden" name="module" value="sociallogin" />
			<input type="hidden" name="act" value="procSocialloginAdminDeleteLogRecord" />
			<input type="hidden" name="xe_validator_id" value="modules/sociallogin/views/log_record/1" />
			<button type="submit" name="log_srl" value="all" class="sla-btn is-danger" @disabled(!$log_record_list)>{{ $lang->all_delete_log_record }}</button>
		</form>
	</div>

	<div class="sla-card sla-table">
		<table>
			<caption>Total: {{ number_format($total_count) }}, Page: {{ number_format($page) }}/{{ number_format($total_page) }}</caption>
			<thead>
				<tr>
					<th scope="col">{{ $lang->no }}</th>
					<th scope="col">{{ $lang->member }}</th>
					<th scope="col">{{ $lang->category }}</th>
					<th scope="col">{{ $lang->sns_service }}</th>
					<th scope="col">{{ $lang->log_result }}</th>
					<th scope="col">{{ $lang->content }}</th>
					<th scope="col">{{ $lang->record_day }}</th>
					<th scope="col">{{ $lang->ipaddress }}</th>
					<th scope="col">{{ $lang->cmd_delete }}</th>
				</tr>
			</thead>
			<tbody>
				@forelse ($log_record_list ?: [] as $no => $val)
					<tr>
						<td>{{ $no }}</td>
						<td>
							@if ($val->nick_name)
								<a href="#popup_menu_area" class="member_{{ $val->member_srl }} author">{{ $val->nick_name }}</a>
							@else
								{{ $val->member_srl ? $lang->leave_member : $lang->not_exists }}
							@endif
						</td>
						<td><span class="sla-badge is-neutral">{{ lang($val->category) }}</span></td>
						<td>{{ empty($val->service) ? '-' : \Rhymix\Modules\Sociallogin\Base::getServiceName($val->service) }}</td>
						<td>
							@if (empty($val->result))
								-
							@else
								<span class="sla-badge{{ ['success' => ' is-success', 'cancel' => ' is-neutral'][$val->result] ?? '' }}">{{ lang('sociallogin.log_result_' . $val->result) }}</span>
								{{ $val->error_code ?? '' }}
							@endif
						</td>
						<td class="is-wide">{{ $val->content }}</td>
						<td>{{ zdate($val->regdate, 'Y-m-d H:i:s') }}</td>
						<td>{{ $val->ipaddress }}</td>
						<td><button type="submit" form="delete_log_form" name="log_srl" value="{{ $val->log_srl }}" class="sla-btn is-danger is-small">{{ $lang->cmd_delete }}</button></td>
					</tr>
				@empty
					<tr><td colspan="9" class="is-empty">{{ $lang->msg_not_exist_data }}</td></tr>
				@endforelse
			</tbody>
		</table>
	</div>

	@include('_pagination')
</div>
