        <form
            method="POST"
            action="{{ $event->exists
                ? route('rsvp.admin.update', $event)
                : route('rsvp.admin.store') }}"
            class="settings-form"
        >
            @csrf
            @if(isset($dialogKey))<input type="hidden" name="_event_form" value="{{ $dialogKey }}">@endif
            @if($useOld)<x-ui.edit-errors />@endif

            @if ($event->exists)
                @method('PUT')
            @endif

            <div class="ui-form-grid">
                @foreach (['title', 'venue'] as $field)
                    <x-ui.input
                        :id="$formId.'-'.$field"
                        :name="$field"
                        :label="__('cheft-rsvp::ui.'.(
                            $field === 'title' ? 'event_title' : $field
                        ))"
                        :old-input="$useOld" :show-error="$useOld" :value="$event->{$field}"
                        :maxlength="$field === 'title' ? 160 : 255"
                        required
                    />
                @endforeach

                <x-ui.select
                    :id="$formId.'-status'"
                    name="status"
                    :label="__('cheft-rsvp::ui.status')"
                >
                    @foreach (['draft', 'published', 'closed', 'cancelled'] as $status)
                        <option
                            value="{{ $status }}"
                            @selected(($useOld ? old('status', $event->status) : $event->status) === $status)
                        >
                            {{ __('cheft-rsvp::ui.'.$status) }}
                        </option>
                    @endforeach
                </x-ui.select>

                @foreach ([
                    'max_companions' => 20,
                    'early_minutes' => 240,
                    'late_minutes' => 240,
                ] as $field => $max)
                    <x-ui.input
                        :id="$formId.'-'.$field"
                        :name="$field"
                        type="number"
                        :label="__('cheft-rsvp::ui.'.$field)"
                        :old-input="$useOld" :show-error="$useOld" :value="$event->{$field}"
                        min="0"
                        :max="$max"
                        required
                    />
                @endforeach

                @foreach (['response_deadline', 'change_deadline'] as $field)
                    <x-ui.date-time
                        :id="$formId.'-'.$field"
                        :name="$field"
                        :label="__('cheft-rsvp::ui.'.$field)"
                        :old-input="$useOld" :show-error="$useOld" :value="$event->{$field}"
                    />
                @endforeach
            </div>

            <div>
                <x-ui.textarea
                    :id="$formId.'-description'"
                    name="description"
                    :label="__('cheft-rsvp::ui.description')"
                    :old-input="$useOld" :show-error="$useOld" :value="$event->description"
                    rows="4"
                    maxlength="5000"
                />
            </div>

            <div class="ui-form-actions">
                <x-ui.button type="submit">
                    {{ __('cheft-rsvp::ui.save') }}
                </x-ui.button>
                @if(isset($dialogKey))<x-ui.button variant="secondary" data-ui-dialog-close>{{ __('accounts.cancel') }}</x-ui.button>@endif
            </div>
        </form>
