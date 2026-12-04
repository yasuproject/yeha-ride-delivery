<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\TicketNote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SupportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SupportTicket::with('notes')->orderByDesc('created_at');

        if ($tenantId = $this->tenantId($request)) {
            $query->where('company_id', $tenantId);
        }

        return response()->json([
            'data' => $query->get()->map(fn (SupportTicket $ticket) => $ticket->toApiArray()),
        ]);
    }

    public function addNote(Request $request, string $ticketId): JsonResponse
    {
        $data = $request->validate([
            'content' => ['required', 'string'],
            'isInternal' => ['sometimes', 'boolean'],
            'authorName' => ['sometimes', 'string'],
            'authorRole' => ['sometimes', 'string'],
        ]);

        $ticket = SupportTicket::findOrFail($ticketId);

        TicketNote::create([
            'id' => 'tn_'.Str::lower(Str::random(10)),
            'support_ticket_id' => $ticket->id,
            'author_name' => $data['authorName'] ?? $request->user()->name,
            'author_role' => $data['authorRole'] ?? $request->user()->role,
            'content' => $data['content'],
            'is_internal' => $data['isInternal'] ?? false,
        ]);

        if ($ticket->status === 'open') {
            $ticket->status = 'in_progress';
            $ticket->save();
        }

        return response()->json($ticket->fresh()->load('notes')->toApiArray());
    }

    public function updateStatus(Request $request, string $ticketId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:open,in_progress,resolved,closed'],
        ]);

        $ticket = SupportTicket::findOrFail($ticketId);
        $ticket->status = $data['status'];
        $ticket->save();

        return response()->json($ticket->fresh()->load('notes')->toApiArray());
    }
}
