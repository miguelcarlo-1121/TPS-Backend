<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\BookingPayment;
use App\Models\User;
use App\Events\MessageSent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MessageController extends Controller
{
    private function canContact(User $user, User $contact): bool
    {
        if ((int) $user->id === (int) $contact->id) {
            return false;
        }

        if ($user->role !== 'AFFILIATE') {
            return true;
        }

        $isAssignedClient = BookingPayment::where('psychologist_user_id', $user->id)
                ->where('user_id', $contact->id)
                ->where('status', '!=', 'rejected')
                ->exists();

        $hasConversation = Message::where(function ($query) use ($user, $contact) {
            $query->where('sender_id', $user->id)->where('receiver_id', $contact->id);
        })->orWhere(function ($query) use ($user, $contact) {
            $query->where('sender_id', $contact->id)->where('receiver_id', $user->id);
        })->exists();

        return $isAssignedClient
            || $hasConversation
            || in_array($contact->role, ['ADMIN', 'AFFILIATE'], true);
    }

    // Get the conversation history.
    public function index(Request $request)
    {
        $data = $request->validate([
            'contact_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $user = $request->user();
        $contact = User::findOrFail($data['contact_id']);
        if (!$this->canContact($user, $contact)) {
            return response()->json(['message' => 'You are not allowed to message this person.'], 403);
        }

        $myId = $user->id;
        $contactId = $contact->id;

        $messages = Message::where(function ($q) use ($myId, $contactId) {
            $q->where('sender_id', $myId)->where('receiver_id', $contactId);
        })->orWhere(function ($q) use ($myId, $contactId) {
            $q->where('sender_id', $contactId)->where('receiver_id', $myId);
        })->orderBy('created_at', 'asc')->get();

        return response()->json($messages);
    }
    // Get the list of all users who can be contacted.
    public function getContacts(Request $request)
    {
        $user = $request->user();
        $usersQuery = User::where('id', '!=', $user->id);
        $clientBookings = BookingPayment::where('status', '!=', 'rejected');
        $sentContacts = DB::table('messages')
            ->select('receiver_id as contact_id')
            ->where('sender_id', $user->id);
        $conversationContactIds = $sentContacts
            ->union(
                DB::table('messages')
                    ->select('sender_id as contact_id')
                    ->where('receiver_id', $user->id)
            )
            ->pluck('contact_id')
            ->filter()
            ->unique()
            ->values();

        if ($user->role === 'AFFILIATE') {
            $clientBookings->where('psychologist_user_id', $user->id);
        }

        $clientIds = $clientBookings->pluck('user_id')->filter()->unique()->values();

        if ($user->role === 'AFFILIATE') {
            $usersQuery->where(function ($query) use ($clientIds, $conversationContactIds) {
                $query->whereIn('role', ['ADMIN', 'AFFILIATE'])
                    ->orWhereIn('id', $clientIds)
                    ->orWhereIn('id', $conversationContactIds);
            });
        }

        $latestMessages = DB::table('messages')
            ->selectRaw(
                'CASE WHEN sender_id = ? THEN receiver_id ELSE sender_id END AS contact_id',
                [$user->id]
            )
            ->selectRaw('MAX(created_at) AS last_message_at')
            ->where(function ($query) use ($user) {
                $query->where('sender_id', $user->id)
                    ->orWhere('receiver_id', $user->id);
            })
            ->groupBy('contact_id')
            ->pluck('last_message_at', 'contact_id');

        $users = $usersQuery
            ->select('id', 'first_name', 'last_name', 'role', 'avatar_path', 'phone')
            ->get()
            ->map(function ($contact) use ($clientIds, $latestMessages) {
                return [
                    'id' => (string) $contact->id,
                    'name' => $contact->first_name . ' ' . $contact->last_name,
                    'role' => $clientIds->contains($contact->id) ? 'CLIENT' : $contact->role,
                    'avatar' => $contact->avatar_url ?: '/img/default-avatar.png',
                    'phone' => $contact->phone,
                    'last_message_at' => $latestMessages[$contact->id] ?? null,
                ];
            })
            ->sortByDesc('last_message_at')
            ->values();

        return response()->json($users);
    }

    // Send a new message.
    public function store(Request $request)
    {
        $data = $request->validate([
            'receiver_id' => ['required', 'integer', 'exists:users,id'],
            'message' => ['required', 'string'],
        ]);

        $user = $request->user();
        $contact = User::findOrFail($data['receiver_id']);
        if (!$this->canContact($user, $contact)) {
            return response()->json(['message' => 'You are not allowed to message this person.'], 403);
        }

        $msg = Message::create([
            'sender_id' => $user->id,
            'receiver_id' => $contact->id,
            'message' => $data['message'],
        ]);

        // Broadcast in real time.
        broadcast(new MessageSent($msg))->toOthers();

        return response()->json($msg->load('sender'));
    }
}