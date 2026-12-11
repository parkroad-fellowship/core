<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Concerns\HandlesMedia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\AttachMediaRequest;
use App\Http\Requests\Member\CreateRequest;
use App\Http\Requests\Member\GetEngagementRequest;
use App\Http\Requests\Member\GetWrappedRequest;
use App\Http\Requests\Member\UpdateRequest;
use App\Http\Resources\Member\Resource;
use App\Jobs\Member\CreateJob;
use App\Jobs\Member\UpdateJob;
use App\Jobs\MemberEngagement\GetEngagementJob;
use App\Models\Member;
use App\Models\MissionWrapped;
use App\Services\Wrapped\WrappedStats;
use Spatie\QueryBuilder\QueryBuilder;

class MemberController extends Controller
{
    use HandlesMedia;

    protected ?string $modelClass = Member::class;

    protected ?string $resourceClass = Resource::class;

    protected int $defaultLimit = 200;

    public function store(CreateRequest $request): Resource
    {
        $member = CreateJob::dispatchSync($request->validated());

        $member = QueryBuilder::for(Member::class)
            ->allowedIncludes(...Member::INCLUDES)
            ->where('ulid', $member->ulid)
            ->firstOrFail();

        return new Resource($member);
    }

    public function update(UpdateRequest $request, string $ulid): Resource
    {
        UpdateJob::dispatchSync($request->validated(), $ulid);

        $member = QueryBuilder::for(Member::class)
            ->allowedIncludes(...Member::INCLUDES)
            ->where('ulid', $ulid)
            ->firstOrFail();

        return new Resource($member);
    }

    public function attachMedia(AttachMediaRequest $request, string $ulid): \App\Http\Resources\Media\Resource
    {
        $member = $this->findMediaOwner($ulid);

        $media = $this->attachUploadedMedia(
            $member,
            $this->uploadedMediaFile($request),
            $request->safe()->string('collection')->toString(),
        );

        return new \App\Http\Resources\Media\Resource($media);
    }

    public function getEngagement(
        GetEngagementRequest $request,
        string $ulid,
    ): \App\Http\Resources\MemberEngagement\Resource {
        $member = Member::query()->where('ulid', $ulid)->firstOrFail();

        $engagementData = GetEngagementJob::dispatchSync($member, $request->validated());

        return new \App\Http\Resources\MemberEngagement\Resource($engagementData);
    }

    /**
     * Live figures for one year. Nothing is stored.
     */
    public function getWrapped(
        GetWrappedRequest $request,
        string $ulid,
        WrappedStats $stats,
    ): \App\Http\Resources\MissionWrapped\Resource {
        $member = Member::query()->where('ulid', $ulid)->firstOrFail();
        $year = $request->integer('year');

        return new \App\Http\Resources\MissionWrapped\Resource(MissionWrapped::preview(
            $member,
            $year,
            $stats->for($member, $year, live: true),
        ));
    }
}
