<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'reference_code',
    'request_date',
    'department_code',
    'request_category',
    'application_system_name',
    'expected_completion_date',
    'expected_completion_time',
    'contact_last_name',
    'contact_first_name',
    'contact_middle_name',
    'contact_suffix_name',
    'office',
    'address',
    'landline',
    'mobile_no',
    'email_address',
    'description_request',
    'description_photos',
    'description_photo_metadata',
    'status',
    'contact_chat_status',
    'contact_chat_requested_at',
    'contact_chat_decided_at',
    'pending_at',
    'checking_at',
    'approved_at',
    'ongoing_at',
    'completed_at',
    'approved_by_name',
    'approved_by_signature',
    'approved_signature_metadata',
    'approved_by_position',
    'approved_by_user_id',
    'approved_date',
    'kmits_date',
    'time_received',
    'actions_taken',
    'action_logs',
    'noted_by_name',
    'noted_by_signature',
    'noted_by_position',
    'noted_by_date_signed',
    'user_id',
    'assigned_to_user_id',
    'assigned_by_user_id',
    'received_by_user_id',
    'received_at',
])]
class ServiceRequest extends Model
{
    protected function casts(): array
    {
        return [
            'request_date' => 'date',
            'expected_completion_date' => 'date',
            'approved_date' => 'date',
            'kmits_date' => 'date',
            'description_photos' => 'array',
            'description_photo_metadata' => 'array',
            'approved_signature_metadata' => 'array',
            'action_logs' => 'array',
            'noted_by_date_signed' => 'date',
            'contact_chat_requested_at' => 'datetime',
            'contact_chat_decided_at' => 'datetime',
            'pending_at' => 'datetime',
            'checking_at' => 'datetime',
            'approved_at' => 'datetime',
            'ongoing_at' => 'datetime',
            'completed_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    public function chatMessages(): HasMany
    {
        return $this->hasMany(ServiceRequestMessage::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function assignedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }

    public function receivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
