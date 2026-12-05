{{--
    The organisation's letterhead: logo, name, station and contact lines.
    One copy for every printed document; the web page draws the same block
    with resources/js/components/letterhead.tsx. Expects $organization.
--}}
@if ($organization['logo'])
    <img class="logo" src="{{ $organization['logo'] }}" alt="">
@endif
<div class="org-name">{{ $organization['name'] }}</div>
@if ($organization['branch'])<div>{{ $organization['branch'] }}</div>@endif
@if ($organization['address'])<div class="muted" style="white-space: pre-line">{{ $organization['address'] }}</div>@endif
@if ($organization['phone'])<div class="muted">{{ $organization['phone'] }}</div>@endif
@if ($organization['email'])<div class="muted">{{ $organization['email'] }}</div>@endif
@if ($organization['taxId'])<div class="muted">Tax ID {{ $organization['taxId'] }}</div>@endif
