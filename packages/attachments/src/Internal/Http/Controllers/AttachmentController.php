<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Http\Controllers;

use Chatom\Attachments\Exceptions\AttachmentsDisabledException;
use Chatom\Attachments\Internal\Http\Requests\UploadAttachmentRequest;
use Chatom\Attachments\Internal\Http\Resources\AttachmentResource;
use Chatom\Attachments\Internal\Services\AttachmentService;
use Chatom\Authorization\Policies\PanelPolicyResolver;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Chatom;
use Chatom\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for attachment uploads (F3): resolve the channel through the
 * service (panel-aware), require the actor to be a member (view-authorized),
 * require the panel's 'attachments' feature to be on, then hand the file to
 * AttachmentService (which validates type/size and stores the binary behind the
 * StorageDriver) and return its metadata. No Eloquent calls and no storage logic
 * live here.
 */
final class AttachmentController extends Controller
{
    public function __construct(
        private readonly Chatom $chatom,
        private readonly PanelPolicyResolver $policies,
        private readonly AttachmentService $attachments,
    ) {}

    /**
     * Store an uploaded file against a channel (write). Membership is the access
     * gate (view-authorized); the panel feature flag gates the capability.
     */
    public function store(UploadAttachmentRequest $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($this->actor($request), $model));

        $this->assertAttachmentsEnabled($request);

        $attachment = $this->attachments->upload(
            channel: $model,
            file: $request->file('file'),
            panel: $this->panel($request),
            actor: $this->actor($request),
        );

        return AttachmentResource::make($attachment)
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Refuse the upload (422) when the channel's panel has attachments turned off.
     */
    private function assertAttachmentsEnabled(Request $request): void
    {
        $panel = $this->chatom->panels()->get($this->panel($request) ?? 'default');

        if (! $panel->featureEnabled('attachments')) {
            throw new AttachmentsDisabledException('Attachments are disabled for this panel.');
        }
    }

    /**
     * Resolve a route-bound channel through the service (panel-aware read), 404 on
     * absence. The controller never queries Eloquent directly.
     */
    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->chatom->channels()->find(id: $id, panel: $this->panel($request));

        if (! $channel instanceof Channel) {
            throw new ChannelNotFoundException("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
