@include('_header')

<div class="sl-admin">
	<div class="sla-toolbar">
		<form action="./" method="get" class="sla-search" no-error-return-url="true">
			<input type="hidden" name="module" value="admin" />
			<input type="hidden" name="act" value="{{ $act }}" />
			<select name="search_target" class="sla-input" aria-label="{{ $lang->search_target }}">
				@foreach ($search_option as $val)
					<option value="{{ $val }}" @selected(($search_target ?? '') === $val)>{{ lang($val) }}</option>
				@endforeach
			</select>
			<input type="search" name="search_keyword" class="sla-input" value="{{ $search_keyword }}" aria-label="{{ $lang->cmd_search }}" />
			<button class="sla-btn is-primary" type="submit">{{ $lang->cmd_search }}</button>
			@if (!empty($search_keyword) || !empty($member_srl) || !empty($service))
				<a class="sla-btn is-text" href="@url(['module' => 'admin', 'act' => $act])">{{ $lang->cmd_cancel }}</a>
			@endif
		</form>
	</div>

	<div class="sla-card sla-table">
		<table>
			<caption>Total: {{ number_format($total_count) }}, Page: {{ number_format($page) }}/{{ number_format($total_page) }}</caption>
			<thead>
				<tr>
					<th scope="col">{{ $lang->no }}</th>
					<th scope="col">{{ $lang->member }}</th>
					<th scope="col">{{ $lang->sns_service }}</th>
					<th scope="col">{{ $lang->profile_name }}</th>
					<th scope="col">{{ $lang->regdate }}</th>
				</tr>
			</thead>
			<tbody>
				@forelse ($sns_list ?: [] as $no => $val)
					<tr>
						<td>{{ $no }}</td>
						<td><a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminSnsList', 'member_srl' => $val->member_srl])">{{ $val->nick_name }}</a></td>
						<td><a href="@url(['module' => 'admin', 'act' => 'dispSocialloginAdminSnsList', 'service' => $val->service])">{{ \Rhymix\Modules\Sociallogin\Base::getServiceName($val->service) }}</a></td>
						<td class="is-wide">
							@if (preg_match('!^https?://!i', $val->profile_url ?? ''))
								<a href="{{ $val->profile_url }}" rel="noopener noreferrer">{{ $val->name }}</a>
							@else
								{{ $val->name }}
							@endif
							@if (in_array($val->email_forwarding ?? '', ['N', 'M'], true))
								<span class="sla-badge is-neutral">{{ $lang->email_forwarding_off }}</span>
							@endif
						</td>
						<td>{{ zdate($val->regdate, 'Y-m-d') }}</td>
					</tr>
				@empty
					<tr><td colspan="5" class="is-empty">{{ $lang->msg_not_exist_data }}</td></tr>
				@endforelse
			</tbody>
		</table>
	</div>

	@include('_pagination')
</div>
