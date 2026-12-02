<?php

namespace App\Observers;

use App\Jobs\TriggerLarkAction;
use App\Jobs\ProcessLarkMinutesLinkJob;
use App\Models\LarkIntegration;
use App\Models\Lead;
use Illuminate\Support\Facades\Log;

class LeadObserver
{
    /**
     * Handle the Lead "created" event.
     */
    public function created(Lead $lead): void
    {
        // Trigger Lark notifications when a new lead is created
        $this->triggerLarkNotification($lead, 'created');
        $this->triggerLarkBaseSync($lead);
    }

    public function updated(Lead $lead): void
    {
        $this->syncRoleAssignments($lead);

        // Trigger Lark notifications for specific fields only
        if ($lead->wasChanged(['company_name', 'email', 'phone', 'funnel_stage_id', 'qualification_status'])) {
            $this->triggerLarkNotification($lead, 'updated');
        }

        if ($lead->wasChanged(['estimated_closing_amount', 'funnel_stage_id'])) {
            $this->triggerConfidentialityAssessment($lead);
        }

        // Trigger automated re-scoring and intelligence evaluation when core business fields change
        $rescoreFields = [
            'industry_id', 'business_category_id', 'estimated_closing_amount', 
            'funnel_stage_id', 'qualification_status', 'website', 'address',
            'company_name', 'brand_name', 'npwp',
        ];
        if ($lead->wasChanged($rescoreFields)) {
            app(\App\Services\Sales\LeadInteractionRescoreService::class)->triggerRescore($lead, 'lead_field_updated');
        }

        // Trigger Lark Minutes fetch & AI processing if a valid Lark meeting link is added/updated directly on the lead
        // (LeadTranscriptController::fetchTranscriptFromLink uses updateQuietly to prevent double-dispatch)
        if ($lead->wasChanged('meeting_link') && !empty($lead->meeting_link)) {
            $parsed = \App\Services\Lark\LarkMeetingUrlParser::parse($lead->meeting_link);
            if ($parsed['valid']) {
                $meetingId = $parsed['type'] === 'meetingId' ? $parsed['id'] : null;
                $minuteToken = $parsed['type'] === 'minuteToken' ? $parsed['id'] : null;

                $alreadyExists = $lead->transcripts()
                    ->where(function ($q) use ($meetingId, $minuteToken, $lead) {
                        if ($meetingId) {
                            $q->orWhere('meeting_id', $meetingId);
                        }
                        if ($minuteToken) {
                            $q->orWhere('minute_token', $minuteToken);
                        }
                        $q->orWhere('source_url', $lead->meeting_link);
                    })
                    ->exists();

                if (!$alreadyExists) {
                    $hasIntegration = LarkIntegration::where('tenant_id', $lead->tenant_id)
                        ->where('is_active', true)
                        ->exists();

                    if ($hasIntegration) {
                        $transcript = $lead->transcripts()->create([
                            'title' => 'Lark Meeting Transcript',
                            'meeting_type' => 'General',
                            'meeting_id' => $meetingId,
                            'minute_token' => $minuteToken,
                            'source_type' => 'link',
                            'source_provider' => 'LARK',
                            'source_url' => $lead->meeting_link,
                            'transcript_text' => '',
                            'recorded_at' => now(),
                            'evaluation_status' => 'pending',
                            'import_status' => 'VALIDATING_LINK',
                        ]);
                        \App\Jobs\ImportLarkMeetingTranscriptJob::dispatch($transcript->id);
                    }
                }
            }
        }

        // Trigger Lark Base Sync on ANY change to the lead data
        $this->triggerLarkBaseSync($lead);
    }

    /**
     * Handle the Lead "deleted" event.
     */
    public function deleted(Lead $lead): void
    {
        // Handle lead deletion if needed
    }

    /**
     * Trigger Lark notification for lead actions
     */
    private function triggerLarkNotification(Lead $lead, string $action): void
    {
        try {
            $integration = LarkIntegration::where('tenant_id', $lead->tenant_id)
                ->where('is_active', true)
                ->first();

            if (! $integration || ! $integration->isModuleEnabled('messenger')) {
                return;
            }

            // Get lead owner's Lark user ID if available
            if ($lead->owner) {
                $larkSsoUser = $lead->owner->larkSsoUser;

                if (! $larkSsoUser) {
                    return;
                }

                $leadData = [
                    'company_name' => $lead->company_name,
                    'industry' => $lead->industry?->name,
                    'email' => $lead->email,
                    'phone' => $lead->phone,
                    'lead_score' => $lead->lead_score,
                    'funnel_stage' => $lead->funnelStage?->name,
                    'qualification_status' => $lead->qualification_status,
                ];

                TriggerLarkAction::dispatch(
                    $lead->tenant_id,
                    'send_lead_notification',
                    [
                        'lead' => $leadData,
                        'action' => $action,
                        'owner_name' => $lead->owner->name,
                    ],
                    $larkSsoUser->lark_user_id,
                    (string) $lead->id
                );
            }
        } catch (\Exception $e) {
            Log::error('Failed to trigger Lark notification', [
                'lead_id' => $lead->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function triggerLarkBaseSync(Lead $lead): void
    {
        try {
            $integration = LarkIntegration::where('tenant_id', $lead->tenant_id)
                ->where('is_active', true)
                ->first();

            if (! $integration || ! $integration->isModuleEnabled('base')) {
                return;
            }

            TriggerLarkAction::dispatch(
                $lead->tenant_id,
                'sync_lead_to_base',
                [],
                null,
                (string) $lead->id
            );
        } catch (\Exception $e) {
            Log::error('Failed to trigger Lark Base sync', [
                'lead_id' => $lead->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function triggerConfidentialityAssessment(Lead $lead): void
    {
        try {
            $service = app(\App\Services\ConfidentialityAssessmentService::class);
            $assessment = $service->assess($lead);

            $lead->confidentialityAssessment()->updateOrCreate(
                ['entity_id' => $lead->id, 'entity_type' => Lead::class],
                [
                    'level' => $assessment['level'],
                    'score' => $assessment['score'],
                    'classification_reason' => $assessment['classification_reason'],
                    'basis' => $assessment['basis'],
                    'recommended_access_handling' => $assessment['recommended_access_handling'],
                    'special_attention' => $assessment['special_attention'],
                ]
            );
        } catch (\Exception $e) {
            Log::error('Failed to update confidentiality assessment', [
                'lead_id' => $lead->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function syncRoleAssignments(Lead $lead): void
    {
        $roleMap = [
            'owner_id' => 'sales',
            'presales_owner_id' => 'presales',
            'am_owner_id' => 'account_manager',
            'csm_owner_id' => 'csm',
        ];

        foreach ($roleMap as $field => $roleType) {
            if ($lead->wasChanged($field)) {
                $newUserId = $lead->$field;
                
                // If the new user_id is null, remove the active assignment
                if (!$newUserId) {
                    \App\Models\LeadRoleAssignment::where('lead_id', $lead->id)
                        ->where('role_type', $roleType)
                        ->where('assignment_status', 'active')
                        ->update([
                            'assignment_status' => 'removed',
                            'removed_at' => now(),
                        ]);
                } else {
                    // Check if this exact assignment already exists and is active
                    $existing = \App\Models\LeadRoleAssignment::where('lead_id', $lead->id)
                        ->where('role_type', $roleType)
                        ->where('assignment_status', 'active')
                        ->first();
                        
                    if (!$existing || $existing->user_id != $newUserId) {
                        // Mark existing as replaced if someone else was there
                        if ($existing) {
                            $existing->update([
                                'assignment_status' => 'replaced',
                                'removed_at' => now(),
                            ]);
                        }
                        
                        // Create new
                        \App\Models\LeadRoleAssignment::create([
                            'lead_id' => $lead->id,
                            'user_id' => $newUserId,
                            'role_type' => $roleType,
                            'assigned_by' => auth()->id() ?? $lead->created_by,
                            'assigned_at' => now(),
                            'assignment_status' => 'active',
                        ]);
                    }
                }
            }
        }
    }
}
