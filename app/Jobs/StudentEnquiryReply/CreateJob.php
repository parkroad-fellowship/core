<?php

namespace App\Jobs\StudentEnquiryReply;

use App\Enums\PRFMorphType;
use App\Models\StudentEnquiry;
use App\Models\StudentEnquiryReply;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;

class CreateJob
{
    use Dispatchable;

    public function __construct(
        public array $data,
    ) {}

    public function handle(): StudentEnquiryReply
    {
        $data = $this->data;

        $studentEnquiry = StudentEnquiry::query()->where('ulid', $data['student_enquiry_ulid'])->first();

        $moderator = PRFMorphType::fromValue($data['commentorable_type'])->getModel()::query()
            ->where('ulid', $data['commentorable_ulid'])
            ->first();

        return StudentEnquiryReply::create([
            'ulid' => Arr::get($data, 'ulid'),
            'student_enquiry_id' => $studentEnquiry->id,
            'commentorable_id' => $moderator->id,
            'commentorable_type' => $data['commentorable_type'],
            'content' => $data['content'],
        ]);
    }
}
