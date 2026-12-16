<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Clock;
use App\Support\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** Read-only: audit records cannot be edited or removed (database trigger). */
class AuditController extends Controller
{
    public function index(Request $request): Response
    {
        $query = AuditLog::query()->orderByDesc('id');

        if ($search = $request->string('q')->trim()->toString()) {
            $like = Search::contains($search);
            $query->where(fn (Builder $q) => $q->where('entity_label', 'ilike', $like)->orWhere('user_name', 'ilike', $like)->orWhere('action', 'ilike', $like));
        }
        if ($type = $request->query('type')) {
            $query->where('entity_type', $type);
        }
        if ($action = $request->query('action')) {
            $query->where('action', $action);
        }
        if (Str::isUuid($user = $request->string('user')->toString())) {
            $query->where('user_id', $user);
        }
        if ($entity = $request->integer('entity')) {
            $query->where('entity_id', $entity);
        }
        if (($from = $request->query('from')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $from)) {
            $query->where('created_at', '>=', Clock::range((string) $from, (string) $from)[0]);
        }
        if (($to = $request->query('to')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $to)) {
            $query->where('created_at', '<', Clock::range((string) $to, (string) $to)[1]);
        }

        return Inertia::render('audit/index', [
            'logs' => $query->paginate(30)->withQueryString()->through(fn (AuditLog $a) => [
                'id' => $a->id,
                'action' => $a->action,
                'type' => $a->entity_type,
                'entityId' => $a->entity_id,
                'label' => $a->entity_label,
                'user' => $a->user_name ?? 'System',
                'old' => $a->old_values,
                'new' => $a->new_values,
                'ip' => $a->ip_address,
                'at' => Clock::dateTime($a->created_at),
            ]),
            'filters' => (object) $request->only(['q', 'type', 'action', 'user', 'from', 'to', 'entity']),
            'types' => AuditLog::query()->whereNotNull('entity_type')->distinct()->orderBy('entity_type')->pluck('entity_type'),
            'actions' => AuditLog::query()->distinct()->orderBy('action')->pluck('action'),
            'users' => User::query()->whereIn('id', AuditLog::query()->select('user_id')->whereNotNull('user_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
