@if ($page_navigation && $total_page > 1)
	<nav class="sla-pagination" aria-label="Pagination">
		@if ($page > 1)
			<a href="{{ getUrl('page', '') }}">{{ $lang->first_page }}</a>
		@endif
		@while ($page_no = $page_navigation->getNextPage())
			<a href="{{ getUrl('page', $page_no) }}" @if ($page_no == $page) class="is-active" aria-current="page" @endif>{{ $page_no }}</a>
		@endwhile
		@if ($page < $total_page)
			<a href="{{ getUrl('page', $total_page) }}">{{ $lang->last_page }}</a>
		@endif
		@if ($total_page > $page_navigation->page_count)
			<form action="./" method="get" no-error-return-url="true">
				@foreach (['module' => 'admin', 'act' => $act, 'search_category' => $search_category ?? '', 'search_service' => $search_service ?? '', 'search_result' => $search_result ?? '', 'search_target' => $search_target ?? '', 'search_keyword' => $search_keyword ?? '', 'service' => $service ?? ''] as $key => $val)
					@if ($val)
						<input type="hidden" name="{{ $key }}" value="{{ $val }}" />
					@endif
				@endforeach
				<input type="number" name="page" class="sla-input" min="1" max="{{ $total_page }}" required aria-label="{{ $lang->cmd_go_to_page }}" />
				<button type="submit" class="sla-btn">{{ $lang->cmd_move }}</button>
			</form>
		@endif
	</nav>
@endif
