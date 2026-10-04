<x-ui.flash-message />

@if ($errors->any())
    <x-ui.alert type="error" class="error-summary">
        <ul>
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </x-ui.alert>
@endif