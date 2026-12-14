@php($searchReturn = \App\Support\SearchContext::url(request()->input('from')))
@if ($searchReturn)
    <a href="{{ $searchReturn }}#mf-return" class="mf-text-link mf-back-link" data-back-to-results>← {{ str_starts_with($searchReturn, '/contributors/') ? 'Back to contributions' : 'Back to results' }}</a>
@endif
