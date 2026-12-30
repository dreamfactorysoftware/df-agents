<?php

namespace DreamFactory\Core\Agents\Models;

use Illuminate\Database\Eloquent\Model;

class AgentActivityLedger extends Model
{
    protected $table = 'agent_activity_ledger';
    public $timestamps = false;

    protected $fillable = [
        'trace_id', 'agent_id', 'user_id', 'role_id', 'app_id',
        'service_name', 'resource', 'table_name', 'verb',
        'status_code', 'row_count', 'duration_ms', 'occurred_at',
        'outcome', 'reason', 'error', 'query_shape', 'client_ip', 'caller', 'console',
        'masked_fields', 'real_fields', 'personal', 'refused_service', 'refused_table', 'started_ms',
    ];

    protected $casts = ['console' => 'boolean'];
}
