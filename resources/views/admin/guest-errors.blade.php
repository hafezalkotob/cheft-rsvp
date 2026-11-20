@if($errors->getBag('rsvpGuests')->any())
<x-ui.alert type="error" class="error-summary"><ul>
@foreach($errors->getBag('rsvpGuests')->all() as $error)<li>{{ $error }}</li>@endforeach
</ul></x-ui.alert>
@endif
