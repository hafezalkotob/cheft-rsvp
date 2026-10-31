<?php

namespace Hafezalkotob\CheftRsvp\Services;

use App\Support\AccountNumbers;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

final class CompanionDetails
{
    public function validate(array $input, int $maximum): array
    {
        $enabled = filter_var($input['has_companions'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $rules = ['has_companions' => 'sometimes|boolean'];
        if ($enabled) {
            $rules += ['guests' => 'required|array|list|min:1|max:'.$maximum,
                'guests.*' => 'required|array:first_name,last_name,phone',
                'guests.*.first_name' => 'required|string|max:100',
                'guests.*.last_name' => 'required|string|max:100',
                'guests.*.phone' => 'required|string|max:40'];
        }
        $data = Validator::make($input, $rules, [], ['guests' => __('cheft-rsvp::ui.companions'), 'guests.*.first_name' => __('cheft-rsvp::ui.guest_first_name'), 'guests.*.last_name' => __('cheft-rsvp::ui.guest_last_name'), 'guests.*.phone' => __('cheft-rsvp::ui.guest_phone')])->validate();
        if (! $enabled) {
            return [];
        }
        $util = PhoneNumberUtil::getInstance();
        $rows = [];
        foreach ($data['guests'] as $index => $row) {
            try {
                $phone = $util->parse(AccountNumbers::digits($row['phone']), 'IR');
                if (! $util->isValidNumber($phone)) {
                    throw new \InvalidArgumentException;
                }
                $number = $util->format($phone, PhoneNumberFormat::E164);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['guests.'.$index.'.phone' => __('extended.invalid_phone')]);
            }
            $rows[] = ['first_name' => trim($row['first_name']), 'last_name' => trim($row['last_name']), 'phone' => $number];
        }

        return $rows;
    }
}
