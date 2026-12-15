<?php

use App\Http\Requests\PaymentInstruction\CreateRequest;
use Illuminate\Support\Facades\Validator;

it('takes an account, paybill or till number with a leading zero', function () {
    $rules = new CreateRequest()->rules();

    foreach (['bank_account_number', 'paybill_number', 'till_number'] as $field) {
        expect(Validator::make([$field => '0012345'], [$field => $rules[$field]])->passes())->toBeTrue();
        expect(Validator::make([$field => '12a'], [$field => $rules[$field]])->passes())->toBeFalse();
    }
});
