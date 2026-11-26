<?php

namespace App\Http\Controllers;

use App\Events\ChatTyping;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * ChatController xử lý toàn bộ logic chat 1-1 (private chat) giữa hai người dùng.
 *
 * Các chức năng chính:
 * - index()                : Hiển thị màn hình chat, load danh sách user và tin nhắn
 * - storeConversation()    : Tạo conversation mới + gửi tin nhắn đầu tiên (khởi tạo chat)
 * - storeMessage()         : Gửi tin nhắn vào conversation đã có
 * - messagesForUser()      : Lấy danh sách tin nhắn với một user cụ thể (AJAX)
 * - storeUserMessage()     : Gửi tin nhắn đến user (tự tạo conversation nếu chưa có)
 * - toggleUserMute()       : Bật/tắt thông báo từ một user cụ thể
 * - storeFriend()          : Thêm bạn bè và mở chat 1-1
 * - deleteMessage()        : Xóa tin nhắn (xóa cho mình hoặc thu hồi cả hai)
 * - searchMessages()       : Tìm kiếm tin nhắn trong conversation
 * - typingUsersForUser()   : Trả về danh sách user đang gõ phím
 * - startTypingForUser()   : Ghi nhận bắt đầu gõ
 * - stopTypingForUser()    : Ghi nhận dừng gõ
 */
class ChatController extends Controller
{
    /**
     * Hiển thị trang chat 1-1.
     *
     * - Lấy danh sách user (loại trừ người bị block và người block mình)
     * - Xác định user đang chat: ưu tiên ?user_id= trong query string, fallback user đầu tiên
     * - Load conversation và tin nhắn của cặp user đang chat
     * - Lấy trạng thái mute của tất cả conversation private (dùng cho sidebar)
     */
    public function index(Request $request)
    {
        $currentUser = Auth::user();

        // Lấy danh sách ID các user liên quan đến block (cả chiều mình block và bị block)
        $blockedUserIds = [];
        if ($currentUser) {
            $blockedByMe  = $currentUser->blockedUsers()->pluck('nguoi_bi_chan_id')->toArray();   // Mình đã block
            $blockedMe    = $currentUser->blockedByUsers()->pluck('nguoi_chan_id')->toArray();    // Người block mình
            $blockedUserIds = array_unique(array_merge($blockedByMe, $blockedMe));
        }

        // Lấy danh sách user để hiển thị sidebar, loại trừ bản thân và các user trong danh sách block
        $users = User::query()
            ->whereKeyNot($currentUser->id)
            ->when(!empty($blockedUserIds), function ($query) use ($blockedUserIds) {
                $query->whereNotIn('id', $blockedUserIds);
            })
            ->orderBy('ten_dang_nhap')
            ->get();

        $selectedUser    = null;
        $conversation    = null;
        $messages        = collect();
        $muteStates      = $this->privateMuteStates($currentUser->id); // Map [user_id => tat_thong_bao]
        $activeUserMuted = false;

        // Xác định user được chọn để chat
        if ($request->filled('user_id') || $users->isNotEmpty()) {
            $selectedUser = $request->filled('user_id')
                ? $users->firstWhere('id', (int) $request->input('user_id'))
                : $users->first(); // Nếu không có query string thì chọn user đầu tiên

            if ($selectedUser) {
                // Tìm conversation private đã tồn tại giữa hai user (không tạo mới ở đây)
                $conversation = $this->findPrivateConversation($currentUser->id, $selectedUser->id);

                if ($conversation) {
                    // Load tin nhắn kèm người gửi và media, sắp xếp tăng dần theo thời gian
                    $messages = $conversation->messages()
                        ->with(['sender', 'media'])
                        ->orderBy('ngay_tao')
                        ->get();
                }

                // Kiểm tra user đang active có bị mute không
                $activeUserMuted = (bool) ($muteStates[$selectedUser->id] ?? false);
            }
        }

        return view('message.chat1-1', compact(
            'currentUser', 'users', 'selectedUser',
            'conversation', 'messages', 'muteStates', 'activeUserMuted'
        ));
    }

    /**
     * Tạo conversation mới (nếu chưa có) và gửi tin nhắn đầu tiên.
     *
     * Thường được gọi khi người dùng nhắn tin lần đầu với ai đó.
     * Kiểm tra block trước khi cho phép tạo conversation.
     */
    public function storeConversation(Request $request)
    {
        // Merge rule validate mặc định với rule bắt buộc phải có user_id
        $data = $this->validateMessageInput($request, [
            'user_id' => ['required', 'integer', 'exists:nguoi_dung,id'],
        ]);

        $currentUser = Auth::user();

        // Không cho phép tự nhắn tin cho chính mình
        abort_if((int) $data['user_id'] === $currentUser->id, 422);

        // Kiểm tra quan hệ block theo cả hai chiều
        abort_if($currentUser->hasAnyBlockRelationship((int) $data['user_id']), 403, 'Bạn không thể nhắn tin với người dùng này.');

        // Tìm conversation đã có; nếu chưa có thì tạo mới
        $conversation = $this->findPrivateConversation($currentUser->id, (int) $data['user_id'])
            ?? $this->createPrivateConversation($currentUser->id, (int) $data['user_id']);

        $message = $this->createMessage($conversation, $currentUser->id, $data['noi_dung'] ?? null, $request);

        if ($request->expectsJson()) {
            return response()->json([
                'conversation_id' => $conversation->id,
                'message'         => $this->formatMessage($message, $currentUser->id),
            ]);
        }

        return redirect()->route('chat.demo', ['user_id' => $data['user_id']]);
    }

    /**
     * Gửi tin nhắn vào một conversation đã tồn tại (chat 1-1).
     *
     * - Kiểm tra conversation phải là loại 'ca_nhan' và người dùng phải là thành viên
     * - Kiểm tra block với người còn lại trong conversation
     */
    public function storeMessage(Request $request, Conversation $conversation)
    {
        $data = $this->validateMessageInput($request);

        $currentUser = Auth::user();

        // Chỉ thành viên của conversation mới được gửi tin
        abort_unless(
            $conversation->loai === 'ca_nhan' && $conversation->members()->whereKey($currentUser->id)->exists(),
            403
        );

        // Lấy ID người còn lại trong conversation để kiểm tra block
        $otherUserId = $conversation->members()
            ->where('nguoi_dung.id', '!=', $currentUser->id)
            ->value('nguoi_dung.id');

        if ($otherUserId) {
            abort_if($currentUser->hasAnyBlockRelationship($otherUserId), 403, 'Bạn không thể nhắn tin với người dùng này.');
        }

        $message = $this->createMessage($conversation, $currentUser->id, $data['noi_dung'] ?? null, $request);

        if ($request->expectsJson()) {
            return response()->json([
                'conversation_id' => $conversation->id,
                'message'         => $this->formatMessage($message, $currentUser->id),
            ]);
        }

        return redirect()->route('chat.demo', ['user_id' => $otherUserId]);
    }

    /**
     * Trả về JSON danh sách tin nhắn giữa người dùng hiện tại và $user.
     * Nếu chưa có conversation thì trả về mảng rỗng (không tạo mới).
     */
    public function messagesForUser(User $user)
    {
        $currentUser = Auth::user();
        abort_if($user->id === $currentUser->id, 422);
        abort_if($currentUser->hasAnyBlockRelationship($user->id), 403, 'Bạn không thể nhắn tin với người dùng này.');

        // Chỉ tìm, không tạo — tránh tạo conversation rỗng khi chỉ load tin nhắn
        $conversation = $this->findPrivateConversation($currentUser->id, $user->id);
        $messages = $conversation
            ? $conversation->messages()->with('media')->orderBy('ngay_tao')->get()
            : collect();

        return response()->json([
            'conversation_id' => $conversation?->id,
            'messages'        => $messages->map(fn (Message $message) => $this->formatMessage($message, $currentUser->id))->values(),
        ]);
    }

    /**
     * Gửi tin nhắn đến $user, tự động tạo conversation nếu chưa có.
     * Endpoint này luôn trả về JSON (dùng cho AJAX).
     */
    public function storeUserMessage(Request $request, User $user)
    {
        $data = $this->validateMessageInput($request);

        $currentUser = Auth::user();
        abort_if($user->id === $currentUser->id, 422);
        abort_if($currentUser->hasAnyBlockRelationship($user->id), 403, 'Bạn không thể nhắn tin với người dùng này.');

        // Tự tạo conversation nếu chưa tồn tại
        $conversation = $this->findPrivateConversation($currentUser->id, $user->id)
            ?? $this->createPrivateConversation($currentUser->id, $user->id);

        $message = $this->createMessage($conversation, $currentUser->id, $data['noi_dung'] ?? null, $request);

        return response()->json([
            'conversation_id' => $conversation->id,
            'message'         => $this->formatMessage($message, $currentUser->id),
        ]);
    }

    /**
     * Bật/tắt thông báo từ $user cho người dùng hiện tại.
     *
     * Tạo conversation nếu chưa có (cần pivot record để lưu trạng thái mute).
     * Toggle: đọc giá trị hiện tại → lấy nghịch đảo → ghi lại.
     */
    public function toggleUserMute(Request $request, User $user)
    {
        $currentUser = Auth::user();
        abort_if($user->id === $currentUser->id, 422);

        // Cần có conversation để có pivot record lưu tat_thong_bao
        $conversation = $this->findPrivateConversation($currentUser->id, $user->id)
            ?? $this->createPrivateConversation($currentUser->id, $user->id);

        // Đọc trạng thái hiện tại rồi đảo ngược
        $muted = ! (bool) $conversation->members()
            ->whereKey($currentUser->id)
            ->firstOrFail()
            ->pivot
            ->tat_thong_bao;

        $conversation->members()->updateExistingPivot($currentUser->id, [
            'tat_thong_bao' => $muted,
        ]);

        $message = $muted
            ? 'Da tat thong bao tu '.$this->displayName($user).'.'
            : 'Da bat lai thong bao tu '.$this->displayName($user).'.';

        if ($request->expectsJson()) {
            return response()->json(['muted' => $muted, 'message' => $message]);
        }

        return back()->with('status', $message);
    }

    /**
     * Trả về danh sách user đang gõ phím trong conversation với $user.
     * Nếu chưa có conversation thì trả về mảng rỗng.
     */
    public function typingUsersForUser(User $user)
    {
        $currentUser = Auth::user();
        abort_if($user->id === $currentUser->id, 422);

        $conversation = $this->findPrivateConversation($currentUser->id, $user->id);

        return response()->json([
            'conversation_id' => $conversation?->id,
            // Nếu chưa có conversation thì không ai đang gõ cả
            'users'           => $conversation ? $this->typingUsers($conversation, $currentUser->id) : [],
        ]);
    }

    /**
     * Ghi nhận người dùng hiện tại bắt đầu gõ phím trong chat với $user.
     * Tạo conversation nếu chưa có (cần ID để làm cache key).
     */
    public function startTypingForUser(User $user)
    {
        $currentUser = Auth::user();
        abort_if($user->id === $currentUser->id, 422);

        $conversation = $this->findPrivateConversation($currentUser->id, $user->id)
            ?? $this->createPrivateConversation($currentUser->id, $user->id);

        $typingUser = $this->typingUserPayload($currentUser);
        $this->rememberTypingUser($conversation, $typingUser);          // Lưu vào cache
        $this->broadcastTyping($conversation, $typingUser, true);       // Broadcast typing=true

        return response()->json([
            'conversation_id' => $conversation->id,
            'typing'          => true,
        ]);
    }

    /**
     * Ghi nhận người dùng hiện tại dừng gõ phím.
     * Nếu chưa có conversation thì không cần làm gì (không có gì để xóa).
     */
    public function stopTypingForUser(User $user)
    {
        $currentUser = Auth::user();
        abort_if($user->id === $currentUser->id, 422);

        $conversation = $this->findPrivateConversation($currentUser->id, $user->id);

        if ($conversation) {
            $typingUser = $this->typingUserPayload($currentUser);
            $this->forgetTypingUser($conversation, $currentUser->id);   // Xóa khỏi cache
            $this->broadcastTyping($conversation, $typingUser, false);  // Broadcast typing=false
        }

        return response()->json(['typing' => false]);
    }

    /**
     * Thêm bạn bè theo email / số điện thoại / tên đăng nhập và mở chat 1-1.
     *
     * Luồng xử lý:
     * 1. Tìm user theo một trong ba trường định danh
     * 2. Tạo/cập nhật quan hệ theo dõi hai chiều với trạng thái 'da_chap_nhan'
     * 3. Tạo thông báo kết bạn cho đối phương
     * 4. Tạo conversation 1-1 nếu chưa có
     * 5. Redirect sang màn hình chat với người bạn vừa thêm
     */
    public function storeFriend(Request $request)
    {
        $data = $request->validate([
            'account' => ['required', 'string', 'max:255'],
        ], [
            'account.required' => 'Nhap email, so dien thoai hoac ten dang nhap can ket ban.',
        ]);

        $currentUser = Auth::user();
        $account     = trim($data['account']);

        // Tìm user bằng email, số điện thoại hoặc tên đăng nhập (OR condition)
        $friend = User::query()
            ->whereKeyNot($currentUser->id)
            ->where(function ($query) use ($account) {
                $query->where('email', $account)
                    ->orWhere('so_dien_thoai', $account)
                    ->orWhere('ten_dang_nhap', $account);
            })
            ->first();

        if (! $friend) {
            return back()
                ->withInput()
                ->withErrors(['account' => 'Khong tim thay tai khoan nay.']);
        }

        // Tạo quan hệ theo dõi chiều: mình → bạn
        // updateOrInsert tránh tạo duplicate nếu đã từng kết bạn trước đó
        DB::table('theo_doi')->updateOrInsert(
            [
                'nguoi_theo_doi_id'      => $currentUser->id,
                'nguoi_duoc_theo_doi_id' => $friend->id,
            ],
            [
                'trang_thai' => 'da_chap_nhan',
                'ngay_tao'   => now(),
            ]
        );

        // Tạo quan hệ theo dõi chiều ngược: bạn → mình (quan hệ hai chiều)
        DB::table('theo_doi')->updateOrInsert(
            [
                'nguoi_theo_doi_id'      => $friend->id,
                'nguoi_duoc_theo_doi_id' => $currentUser->id,
            ],
            [
                'trang_thai' => 'da_chap_nhan',
                'ngay_tao'   => now(),
            ]
        );

        // Tạo thông báo kết bạn cho đối phương (updateOrCreate tránh spam thông báo)
        \App\Models\ThongBao::updateOrCreate(
            [
                'nguoi_dung_id'      => $friend->id,
                'nguoi_thuc_hien_id' => $currentUser->id,
                'loai'               => 'ket_ban',
            ],
            [
                'da_doc'   => false,
                'ngay_tao' => now(),
            ]
        );

        // Mở conversation 1-1 (tạo mới nếu chưa có)
        $conversation = $this->findPrivateConversation($currentUser->id, $friend->id)
            ?? $this->createPrivateConversation($currentUser->id, $friend->id);

        return redirect()
            ->route('chat.demo', ['user_id' => $friend->id])
            ->with('status', 'Da ket ban voi '.$friend->ten_dang_nhap.' va mo chat 1-1.');
    }

    /**
     * Xóa tin nhắn trong chat 1-1.
     *
     * Hai chế độ:
     * - 'ca_nhan' : Chỉ ẩn với người gửi, người nhận vẫn thấy bình thường
     * - 'ca_hai'  : Thu hồi hoàn toàn, ẩn với cả hai phía
     *
     * Chỉ người gửi mới được xóa tin nhắn của mình.
     */
    public function deleteMessage(Request $request, Message $message)
    {
        $currentUser = Auth::user();

        // Chỉ người gửi mới có quyền xóa
        abort_if($message->nguoi_gui_id !== $currentUser->id, 403);

        // Tin nhắn phải thuộc conversation 1-1 mà người dùng là thành viên
        abort_unless(
            $message->conversation->loai === 'ca_nhan'
            && $message->conversation->members()->whereKey($currentUser->id)->exists(),
            403
        );

        $data = $request->validate([
            'type' => ['required', 'in:ca_nhan,ca_hai'],
        ]);

        // Ghi kiểu xóa vào DB; formatMessage sẽ dựa vào đây để ẩn nội dung
        $message->update(['kieu_xoa' => $data['type']]);

        return response()->json([
            'message' => $this->formatMessage($message->load('media'), $currentUser->id),
        ]);
    }

    /**
     * Tìm kiếm tin nhắn trong conversation 1-1 theo từ khóa.
     *
     * - Chỉ tìm trong tin nhắn có nội dung text, bỏ qua tin nhắn chỉ có media
     * - Bỏ qua tin nhắn đã bị thu hồi cho cả hai (ca_hai)
     * - Kết quả phân trang 20 bản ghi, mới nhất lên đầu
     */
    public function searchMessages(Request $request, Conversation $conversation)
    {
        $currentUser = Auth::user();

        // Chỉ thành viên conversation mới được tìm kiếm
        abort_unless(
            $conversation->loai === 'ca_nhan' && $conversation->members()->whereKey($currentUser->id)->exists(),
            403
        );

        $data = $request->validate([
            'keyword' => ['required', 'string', 'min:1', 'max:255'],
        ], [
            'keyword.required' => 'Vui long nhap tu khoa tim kiem.',
            'keyword.min'      => 'Tu khoa phai co it nhat 1 ky tu.',
        ]);

        $keyword  = trim($data['keyword']);
        $messages = $conversation->messages()
            ->with(['sender', 'media'])
            ->whereNotNull('noi_dung')                          // Chỉ tin nhắn có text
            ->where('noi_dung', 'like', '%'.$keyword.'%')       // Tìm gần đúng (LIKE)
            ->where(function ($query) {
                // Bỏ qua tin nhắn đã thu hồi cho cả hai; vẫn hiển thị tin xóa phía cá nhân
                $query->whereNull('kieu_xoa')
                    ->orWhere('kieu_xoa', '!=', 'ca_hai');
            })
            ->orderBy('ngay_tao', 'desc')
            ->paginate(20);

        return response()->json([
            'keyword'      => $keyword,
            'total'        => $messages->total(),
            'messages'     => $messages->map(fn (Message $message) => $this->formatMessage($message, $currentUser->id))->values(),
            'current_page' => $messages->currentPage(),
            'last_page'    => $messages->lastPage(),
        ]);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Tìm conversation 1-1 đã tồn tại giữa hai user.
     *
     * Điều kiện: loại 'ca_nhan', có đúng 2 thành viên là firstUserId và secondUserId.
     * Dùng withCount + firstWhere để đảm bảo không lấy nhầm conversation nhóm
     * mà tình cờ cũng có cả hai user làm thành viên.
     *
     * Trả về null nếu chưa có conversation nào.
     */
    private function findPrivateConversation(int $firstUserId, int $secondUserId): ?Conversation
    {
        return Conversation::query()
            ->where('loai', 'ca_nhan')
            ->whereHas('members', fn ($query) => $query->whereKey($firstUserId))
            ->whereHas('members', fn ($query) => $query->whereKey($secondUserId))
            ->withCount('members')
            ->get()
            ->firstWhere('members_count', 2); // Đảm bảo đúng 2 thành viên, không nhiều hơn
    }

    /**
     * Tạo conversation 1-1 mới giữa hai user.
     * Cả hai đều có vai trò 'thanh_vien' (không có quản trị viên trong chat 1-1).
     */
    private function createPrivateConversation(int $firstUserId, int $secondUserId): Conversation
    {
        $conversation = Conversation::create(['loai' => 'ca_nhan']);
        $conversation->members()->attach([
            $firstUserId  => ['vai_tro' => 'thanh_vien'],
            $secondUserId => ['vai_tro' => 'thanh_vien'],
        ]);

        return $conversation;
    }

    /**
     * Lấy trạng thái mute của tất cả conversation 1-1 của người dùng hiện tại.
     *
     * Trả về Collection keyed theo user_id của người còn lại:
     *   [other_user_id => tat_thong_bao (0/1)]
     *
     * Dùng raw JOIN thay vì Eloquent để tránh N+1 khi load sidebar nhiều user.
     */
    private function privateMuteStates(int $currentUserId)
    {
        return DB::table('thanh_vien_nhom as mine')
            ->join('cuoc_tro_chuyen as conversations', 'conversations.id', '=', 'mine.cuoc_tro_chuyen_id')
            ->join('thanh_vien_nhom as others', 'others.cuoc_tro_chuyen_id', '=', 'mine.cuoc_tro_chuyen_id')
            ->where('conversations.loai', 'ca_nhan')
            ->where('mine.nguoi_dung_id', $currentUserId)           // Hàng của chính mình
            ->where('others.nguoi_dung_id', '!=', $currentUserId)   // Hàng của người kia
            ->pluck('mine.tat_thong_bao', 'others.nguoi_dung_id');  // Lấy trạng thái mute của mình, key = ID người kia
    }

    /**
     * Tạo tin nhắn mới, lưu file đính kèm, cập nhật cache và gửi thông báo.
     *
     * Đây là helper dùng chung cho storeConversation(), storeMessage(), storeUserMessage().
     *
     * Luồng:
     * 1. Tạo bản ghi Message
     * 2. Lưu file đính kèm (nếu có)
     * 3. Tăng dung lượng cache người dùng
     * 4. touch() conversation để cập nhật thời gian, sắp xếp lại danh sách
     * 5. Xóa trạng thái typing, broadcast typing=false
     * 6. Gửi thông báo cho thành viên chưa tắt thông báo
     */
    private function createMessage(Conversation $conversation, int $senderId, ?string $content, Request $request): Message
    {
        // Nội dung rỗng/khoảng trắng lưu thành null (tin nhắn chỉ có đính kèm)
        $message = Message::create([
            'cuoc_tro_chuyen_id' => $conversation->id,
            'nguoi_gui_id'       => $senderId,
            'noi_dung'           => filled($content) ? trim($content) : null,
        ]);

        $this->storeAttachments($message, $request);

        // Tăng dung lượng cache: 0.05 MB mỗi tin nhắn text, +2 MB mỗi file đính kèm
        $cacheSizeToAdd = 0.05;
        if ($request->hasFile('attachments')) {
            $cacheSizeToAdd += count($request->file('attachments')) * 2.0;
        }
        \DB::table('cai_dat_nguoi_dung')
            ->where('nguoi_dung_id', $senderId)
            ->increment('dung_luong_cache', $cacheSizeToAdd);

        // Cập nhật updated_at của conversation để đẩy lên đầu danh sách chat gần đây
        $conversation->touch();

        // Xóa typing indicator của người gửi và broadcast trạng thái dừng gõ
        $this->forgetTypingUser($conversation, $senderId);
        $sender = Auth::user();
        if ($sender) {
            $this->broadcastTyping($conversation, $this->typingUserPayload($sender), false);
        }

        // Gửi thông báo cho các thành viên khác chưa tắt thông báo conversation này
        $otherMembers = $conversation->members()
            ->where('nguoi_dung.id', '!=', $senderId)
            ->wherePivot('tat_thong_bao', false)
            ->get();

        foreach ($otherMembers as $member) {
            \App\Models\ThongBao::create([
                'nguoi_dung_id'      => $member->id,
                'nguoi_thuc_hien_id' => $senderId,
                'loai'               => 'tin_nhan',
                'ngay_tao'           => now(),
            ]);
        }

        return $message->load('media'); // Load media trước khi trả về để tránh lazy load sau
    }

    /**
     * Validate input tin nhắn với các rule mặc định, có thể merge thêm rule tùy từng endpoint.
     *
     * Rule mặc định:
     * - noi_dung  : nullable string, bắt buộc nếu không có attachments
     * - attachments: tối đa 6 file, mỗi file tối đa 20MB, chỉ các định dạng được phép
     *
     * @param  array  $rules  Rule bổ sung (ví dụ: ['user_id' => [...]])
     */
    private function validateMessageInput(Request $request, array $rules = []): array
    {
        $defaultRules = [
            'noi_dung'      => ['nullable', 'string', 'max:5000', 'required_without:attachments'],
            'attachments'   => ['nullable', 'array', 'max:6'],
            'attachments.*' => ['file', 'max:20480',
                'mimes:jpg,jpeg,png,gif,webp,mp4,mov,avi,webm,mp3,wav,ogg,m4a,weba,pdf,doc,docx,xls,xlsx,ppt,pptx,txt,zip,rar'],
        ];

        // array_merge: rule truyền vào sẽ ghi đè rule mặc định nếu cùng key
        return $request->validate(array_merge($defaultRules, $rules), [
            'noi_dung.required_without' => 'Nhap tin nhan hoac chon tep de gui.',
            'attachments.*.max'         => 'Moi tep toi da 20MB.',
            'attachments.*.mimes'       => 'Chi ho tro anh, video, am thanh va cac tep pho bien.',
        ]);
    }

    /**
     * Lưu các file đính kèm lên disk và tạo bản ghi media liên kết với tin nhắn.
     *
     * - Tên file dùng UUID để tránh trùng lặp và không lộ tên gốc
     * - Phân loại MIME type → hinh_anh / video / am_thanh / tap_tin
     * - Bỏ qua file upload bị lỗi (isValid() = false)
     */
    private function storeAttachments(Message $message, Request $request): void
    {
        if (! $request->hasFile('attachments')) {
            return;
        }

        $directory = public_path('uploads/message-media');
        File::ensureDirectoryExists($directory); // Tạo thư mục nếu chưa tồn tại

        foreach ($request->file('attachments') as $file) {
            if (! $file->isValid()) {
                continue; // Bỏ qua file bị lỗi khi upload
            }

            $mediaType = $this->mediaType($file->getMimeType());
            $extension = $file->getClientOriginalExtension();
            $filename  = Str::uuid().($extension ? '.'.$extension : ''); // UUID.ext hoặc chỉ UUID nếu không có extension
            $file->move($directory, $filename);

            $message->media()->create([
                'loai'      => $mediaType,
                'duong_dan' => 'uploads/message-media/'.$filename,
            ]);
        }
    }

    /**
     * Xác định loại media từ MIME type.
     *
     * Trả về:
     * - 'hinh_anh' cho image/* (jpg, png, gif, webp, ...)
     * - 'video'    cho video/* (mp4, mov, avi, ...)
     * - 'am_thanh' cho audio/* (mp3, wav, ogg, ...)
     * - 'tap_tin'  cho tất cả loại khác (pdf, doc, zip, ...)
     */
    private function mediaType(?string $mimeType): string
    {
        if (Str::startsWith((string) $mimeType, 'image/')) {
            return 'hinh_anh';
        }

        if (Str::startsWith((string) $mimeType, 'video/')) {
            return 'video';
        }

        if (Str::startsWith((string) $mimeType, 'audio/')) {
            return 'am_thanh';
        }

        return 'tap_tin'; // Mặc định cho tất cả loại file không xác định
    }

    /**
     * Trả về tên hiển thị của user theo thứ tự ưu tiên:
     * tên đăng nhập → email → 'nguoi dung nay' (fallback cuối)
     */
    private function displayName(User $user): string
    {
        return $user->ten_dang_nhap ?: ($user->email ?: 'nguoi dung nay');
    }

    /**
     * Lấy danh sách user đang gõ phím trong conversation, loại trừ người dùng hiện tại.
     * Các entry đã hết hạn (expires_at quá khứ) được lọc bỏ trong currentTypingMap().
     */
    private function typingUsers(Conversation $conversation, int $currentUserId): array
    {
        $users = $this->currentTypingMap($conversation);
        unset($users[$currentUserId]); // Không hiển thị chính mình trong danh sách "đang gõ"

        return array_values($users);
    }

    /**
     * Lưu thông tin typing của user vào cache với thời gian hết hạn 4 giây.
     * Dùng user ID làm key để tránh duplicate khi cùng user gọi nhiều lần liên tiếp.
     */
    private function rememberTypingUser(Conversation $conversation, array $user): void
    {
        $users = $this->currentTypingMap($conversation);
        $users[$user['id']] = array_merge($user, [
            'expires_at' => now()->addSeconds(4)->timestamp, // Tự hết hạn sau 4 giây không có heartbeat
        ]);

        Cache::put($this->typingCacheKey($conversation), $users, now()->addMinutes(5));
    }

    /**
     * Xóa thông tin typing của user khỏi cache.
     * Được gọi khi user dừng gõ hoặc vừa gửi tin nhắn xong.
     */
    private function forgetTypingUser(Conversation $conversation, int $userId): void
    {
        $users = $this->currentTypingMap($conversation);
        unset($users[$userId]);

        Cache::put($this->typingCacheKey($conversation), $users, now()->addMinutes(5));
    }

    /**
     * Đọc map typing hiện tại từ cache và lọc bỏ các entry đã hết hạn.
     * Trả về mảng keyed theo user ID để dễ thao tác thêm/xóa.
     */
    private function currentTypingMap(Conversation $conversation): array
    {
        $now   = now()->timestamp;
        $users = Cache::get($this->typingCacheKey($conversation), []);

        // Lọc bỏ các entry hết hạn (client không gửi heartbeat trong 4 giây)
        return collect($users)
            ->filter(fn ($user) => ($user['expires_at'] ?? 0) > $now)
            ->all();
    }

    /**
     * Tạo cache key cho typing indicator của conversation.
     * Format: "chat_typing:{conversation_id}"
     */
    private function typingCacheKey(Conversation $conversation): string
    {
        return 'chat_typing:'.$conversation->id;
    }

    /**
     * Tạo mảng thông tin tối giản của user để dùng trong typing indicator.
     * Bao gồm: id, tên hiển thị, chữ cái đầu (initial) cho avatar fallback, URL avatar.
     *
     * Gọi displayName() hai lần để lấy initial — có thể tối ưu bằng cách cache vào biến.
     */
    private function typingUserPayload(User $user): array
    {
        return [
            'id'         => $user->id,
            'name'       => $this->displayName($user),
            'initial'    => mb_strtoupper(mb_substr($this->displayName($user), 0, 1)), // Chữ cái đầu tiên của tên
            'avatar_url' => $user->anh_dai_dien ? asset('storage/'.$user->anh_dai_dien) : null,
        ];
    }

    /**
     * Broadcast sự kiện typing đến các thành viên khác qua WebSocket (toOthers()).
     *
     * Nếu broadcasting chưa được cấu hình (thường trong môi trường local),
     * lỗi sẽ bị bắt và bỏ qua — client fallback sang HTTP polling để lấy danh sách typing.
     */
    private function broadcastTyping(Conversation $conversation, array $user, bool $typing): void
    {
        try {
            broadcast(new ChatTyping($conversation->id, $user, $typing))->toOthers();
        } catch (\Throwable) {
            // Bỏ qua lỗi broadcast; HTTP polling vẫn đảm bảo typing indicator hoạt động
        }
    }

    /**
     * Chuyển đổi model Message thành mảng JSON trả về client.
     *
     * Xử lý ba trạng thái hiển thị:
     * - Bình thường       : Trả về đầy đủ content và attachments
     * - Thu hồi (ca_hai)  : content = null, attachments = [] — ẩn với cả hai phía
     * - Xóa phía mình (ca_nhan): Ẩn với người gửi, người nhận vẫn thấy bình thường
     *
     * Lưu ý: is_deleted chỉ true khi người dùng hiện tại là người gửi và đã xóa phía mình.
     */
    private function formatMessage(Message $message, int $currentUserId): array
    {
        $isRecalledForBoth = $message->kieu_xoa === 'ca_hai';                                            // Thu hồi cho tất cả
        $isDeletedForMe    = $message->kieu_xoa === 'ca_nhan' && $message->nguoi_gui_id === $currentUserId; // Chỉ ẩn với người gửi

        return [
            'id'          => $message->id,
            'sender_id'   => $message->nguoi_gui_id,
            // Ẩn nội dung nếu bị thu hồi hoặc người gửi tự xóa phía mình
            'content'     => ($isRecalledForBoth || $isDeletedForMe) ? null : $message->noi_dung,
            // Ẩn đính kèm tương tự nội dung
            'attachments' => ($isRecalledForBoth || $isDeletedForMe) ? [] : $message->media->map(fn ($media) => [
                'type' => $media->loai,
                'url'  => asset($media->duong_dan),
                'name' => basename($media->duong_dan),
            ])->values(),
            'time'        => optional($message->ngay_tao)->format('H:i'),
            'is_mine'     => $message->nguoi_gui_id === $currentUserId,  // True nếu mình là người gửi
            'is_recalled' => $isRecalledForBoth,                          // True nếu đã thu hồi cho cả hai
            'is_deleted'  => $isDeletedForMe,                             // True nếu chỉ xóa phía người gửi
        ];
    }
}