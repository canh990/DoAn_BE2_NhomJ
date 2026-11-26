<?php

namespace App\Http\Controllers;

use App\Events\ChatTyping;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * GroupChatController xử lý toàn bộ logic chat nhóm.
 *
 * Các chức năng chính:
 * - index()         : Hiển thị màn hình chat nhóm, load danh sách nhóm và tin nhắn
 * - store()         : Tạo nhóm mới, upload ảnh nhóm, thêm thành viên
 * - messages()      : Trả về danh sách tin nhắn nhóm qua AJAX (JSON)
 * - storeMessage()  : Lưu tin nhắn mới (text + đính kèm), phát sự kiện typing
 * - toggleMute()    : Bật/tắt thông báo cho người dùng hiện tại trong nhóm
 * - deleteMessage() : Xóa tin nhắn (xóa cho mình hoặc xóa cho cả hai)
 * - searchMessages(): Tìm kiếm tin nhắn theo từ khóa
 * - typingUsers()   : Trả về danh sách người đang gõ phím
 * - startTyping()   : Ghi nhận người dùng bắt đầu gõ
 * - stopTyping()    : Ghi nhận người dùng dừng gõ
 */
class GroupChatController extends Controller
{
    /**
     * Hiển thị trang chat nhóm.
     *
     * - Lấy danh sách tất cả user khác (để tạo nhóm mới)
     * - Lấy danh sách nhóm mà người dùng hiện tại là thành viên
     * - Xác định nhóm đang active: ưu tiên query string ?group_id=, nếu không có thì lấy nhóm đầu tiên
     * - Load toàn bộ tin nhắn của nhóm active (kèm sender và media đính kèm)
     * - Kiểm tra trạng thái mute của người dùng trong nhóm active
     */
    public function index(Request $request)
    {
        $currentUser = Auth::user();

        // Lấy tất cả user trừ người dùng hiện tại, sắp xếp theo tên đăng nhập
        $users = User::query()
            ->whereKeyNot($currentUser->id)
            ->orderBy('ten_dang_nhap')
            ->get();

        // Lấy các nhóm mà người dùng là thành viên, eager load members và tin nhắn mới nhất
        $groups = Conversation::query()
            ->where('loai', 'nhom')
            ->whereHas('members', fn ($query) => $query->whereKey($currentUser->id))
            ->with(['members', 'messages' => fn ($query) => $query->latest('ngay_tao')->limit(1)])
            ->orderByDesc('ngay_cap_nhat')
            ->get();

        $activeGroup = null;
        $messages = collect();

        // Ưu tiên nhóm được chỉ định qua query string, nếu không thì lấy nhóm đầu tiên
        if ($request->filled('group_id')) {
            $activeGroup = $groups->firstWhere('id', (int) $request->input('group_id'));
        } elseif ($groups->isNotEmpty()) {
            $activeGroup = $groups->first();
        }

        // Load tin nhắn của nhóm active theo thứ tự thời gian tăng dần
        if ($activeGroup instanceof Conversation) {
            $messages = $activeGroup->messages()
                ->with(['sender', 'media'])
                ->orderBy('ngay_tao')
                ->get();
        }

        // Kiểm tra người dùng hiện tại có tắt thông báo nhóm active không
        $activeGroupMuted = $activeGroup instanceof Conversation
            ? (bool) optional($activeGroup->members->firstWhere('id', $currentUser->id)?->pivot)->tat_thong_bao
            : false;

        return view('message.group', compact('currentUser', 'users', 'groups', 'activeGroup', 'messages', 'activeGroupMuted'));
    }

    /**
     * Tạo cuộc trò chuyện nhóm mới.
     *
     * Luồng xử lý:
     * 1. Validate input: tên nhóm, ảnh nhóm (optional), danh sách thành viên
     * 2. Lọc danh sách member: bỏ chính mình, bỏ duplicate
     * 3. Upload ảnh nhóm nếu có (lưu vào public/uploads/group-avatars/)
     * 4. Tạo bản ghi Conversation với loại 'nhom'
     * 5. Attach người tạo với vai trò 'quan_tri', các thành viên khác là 'thanh_vien'
     * 6. Redirect sang nhóm vừa tạo
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'ten_nhom'    => ['required', 'string', 'max:100'],
            'anh_nhom'    => ['nullable', 'image', 'max:2048'],        // Tối đa 2MB
            'member_ids'  => ['required', 'array', 'min:1'],
            'member_ids.*'=> ['integer', 'exists:nguoi_dung,id'],
        ], [
            'ten_nhom.required'  => 'Nhap ten nhom.',
            'member_ids.required'=> 'Chon it nhat 1 thanh vien.',
            'member_ids.min'     => 'Chon it nhat 1 thanh vien.',
        ]);

        $currentUser = Auth::user();

        // Loại bỏ chính người tạo khỏi danh sách member, bỏ duplicate
        $memberIds = collect($data['member_ids'])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id !== $currentUser->id)
            ->unique()
            ->values();

        // Sau khi lọc nếu không còn ai thì báo lỗi 422
        abort_if($memberIds->isEmpty(), 422);

        // Upload ảnh nhóm: đặt tên file ngẫu nhiên bằng UUID để tránh trùng
        $avatarPath = null;
        if ($request->hasFile('anh_nhom')) {
            $avatar   = $request->file('anh_nhom');
            $filename = Str::uuid().'.'.$avatar->getClientOriginalExtension();
            $avatar->move(public_path('uploads/group-avatars'), $filename);
            $avatarPath = 'uploads/group-avatars/'.$filename;
        }

        // Tạo conversation nhóm
        $group = Conversation::create([
            'loai'     => 'nhom',
            'ten_nhom' => $data['ten_nhom'],
            'anh_nhom' => $avatarPath,
        ]);

        // Người tạo nhóm = quản trị viên
        $group->members()->attach([
            $currentUser->id => ['vai_tro' => 'quan_tri'],
        ]);

        // Các thành viên được mời = thành viên thường
        $group->members()->attach(
            $memberIds->mapWithKeys(fn ($id) => [$id => ['vai_tro' => 'thanh_vien']])->all()
        );

        return redirect()
            ->route('chat.groups.index', ['group_id' => $group->id])
            ->with('status', 'Da tao nhom '.$group->ten_nhom.'.');
    }

    /**
     * Trả về JSON danh sách tin nhắn của nhóm.
     * Chỉ thành viên của nhóm mới được gọi endpoint này (kiểm tra qua authorizeGroupMember).
     */
    public function messages(Conversation $conversation)
    {
        $this->authorizeGroupMember($conversation);

        $currentUser = Auth::user();

        // Load tin nhắn kèm người gửi và media, sắp xếp theo thứ tự thời gian tăng dần
        $messages = $conversation->messages()
            ->with(['sender', 'media'])
            ->orderBy('ngay_tao')
            ->get();

        return response()->json([
            // Định dạng từng tin nhắn theo cấu trúc chuẩn trả về client
            'messages' => $messages->map(fn (Message $message) => $this->formatMessage($message, $currentUser->id))->values(),
        ]);
    }

    /**
     * Lưu tin nhắn mới vào nhóm.
     *
     * Luồng xử lý:
     * 1. Kiểm tra quyền thành viên
     * 2. Validate nội dung và file đính kèm
     * 3. Tạo bản ghi Message
     * 4. Lưu các file đính kèm (nếu có)
     * 5. Cập nhật dung lượng cache của người dùng
     * 6. Cập nhật timestamp nhóm, xóa trạng thái typing, gửi thông báo
     * 7. Trả về JSON hoặc redirect tùy loại request
     */
    public function storeMessage(Request $request, Conversation $conversation)
    {
        $this->authorizeGroupMember($conversation);

        $data = $request->validate([
            // Nội dung có thể null nếu có đính kèm; bắt buộc nếu không có đính kèm
            'noi_dung'      => ['nullable', 'string', 'max:5000', 'required_without:attachments'],
            'attachments'   => ['nullable', 'array', 'max:6'],          // Tối đa 6 file
            'attachments.*' => ['file', 'max:20480',                    // Mỗi file tối đa 20MB
                'mimes:jpg,jpeg,png,gif,webp,mp4,mov,avi,webm,mp3,wav,ogg,m4a,weba,pdf,doc,docx,xls,xlsx,ppt,pptx,txt,zip,rar'],
        ], [
            'noi_dung.required_without' => 'Nhap tin nhan hoac chon tep de gui.',
            'attachments.*.max'         => 'Moi tep toi da 20MB.',
            'attachments.*.mimes'       => 'Chi ho tro anh, video, am thanh va cac tep pho bien.',
        ]);

        // Tạo tin nhắn; nội dung rỗng/khoảng trắng sẽ được lưu là null
        $message = Message::create([
            'cuoc_tro_chuyen_id' => $conversation->id,
            'nguoi_gui_id'       => Auth::id(),
            'noi_dung'           => filled($data['noi_dung'] ?? null) ? trim($data['noi_dung']) : null,
        ]);

        // Lưu file đính kèm vào disk và tạo bản ghi media
        $this->storeAttachments($message, $request);

        // Tăng dung lượng cache: 0.05 MB cho mỗi tin nhắn text, +2 MB cho mỗi file đính kèm
        $cacheSizeToAdd = 0.05;
        if ($request->hasFile('attachments')) {
            $cacheSizeToAdd += count($request->file('attachments')) * 2.0;
        }
        \DB::table('cai_dat_nguoi_dung')
            ->where('nguoi_dung_id', Auth::id())
            ->increment('dung_luong_cache', $cacheSizeToAdd);

        // Cập nhật thời gian sửa đổi nhóm để sắp xếp lại danh sách nhóm
        $conversation->touch();

        // Xóa trạng thái "đang gõ" của người gửi và broadcast sự kiện typing=false
        $this->forgetTypingUser($conversation, Auth::id());
        $this->broadcastTyping($conversation, $this->typingUserPayload(Auth::user()), false);

        // Gửi thông báo cho các thành viên chưa tắt thông báo nhóm
        $this->notifyUnmutedMembers($conversation, Auth::id());

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $this->formatMessage($message->load(['sender', 'media']), Auth::id()),
            ]);
        }

        return redirect()->route('chat.groups.index', ['group_id' => $conversation->id]);
    }

    /**
     * Bật/tắt thông báo nhóm cho người dùng hiện tại.
     *
     * - Đọc giá trị tat_thong_bao hiện tại từ pivot table
     * - Lấy nghịch đảo (toggle) rồi ghi lại
     * - Trả về JSON kèm trạng thái mới hoặc redirect kèm flash message
     */
    public function toggleMute(Request $request, Conversation $conversation)
    {
        $this->authorizeGroupMember($conversation);

        $currentUserId = Auth::id();

        // Lấy trạng thái mute hiện tại rồi đảo ngược
        $muted = ! (bool) $conversation->members()
            ->whereKey($currentUserId)
            ->firstOrFail()
            ->pivot
            ->tat_thong_bao;

        // Ghi trạng thái mới vào pivot table (bảng trung gian conversation_user)
        $conversation->members()->updateExistingPivot($currentUserId, [
            'tat_thong_bao' => $muted,
        ]);

        $message = $muted
            ? 'Da tat thong bao nhom '.$conversation->ten_nhom.'.'
            : 'Da bat lai thong bao nhom '.$conversation->ten_nhom.'.';

        if ($request->expectsJson()) {
            return response()->json([
                'muted'   => $muted,
                'message' => $message,
            ]);
        }

        return back()->with('status', $message);
    }

    /**
     * Trả về danh sách user đang gõ phím trong nhóm (trừ người dùng hiện tại).
     */
    public function typingUsers(Conversation $conversation)
    {
        $this->authorizeGroupMember($conversation);

        return response()->json([
            'conversation_id' => $conversation->id,
            'users'           => $this->activeTypingUsers($conversation, Auth::id()),
        ]);
    }

    /**
     * Ghi nhận người dùng hiện tại bắt đầu gõ phím.
     * Lưu vào cache và broadcast sự kiện typing=true đến các thành viên khác.
     */
    public function startTyping(Conversation $conversation)
    {
        $this->authorizeGroupMember($conversation);

        $typingUser = $this->typingUserPayload(Auth::user());
        $this->rememberTypingUser($conversation, $typingUser);
        $this->broadcastTyping($conversation, $typingUser, true);

        return response()->json([
            'conversation_id' => $conversation->id,
            'typing'          => true,
        ]);
    }

    /**
     * Ghi nhận người dùng hiện tại dừng gõ phím.
     * Xóa khỏi cache và broadcast sự kiện typing=false.
     */
    public function stopTyping(Conversation $conversation)
    {
        $this->authorizeGroupMember($conversation);

        $typingUser = $this->typingUserPayload(Auth::user());
        $this->forgetTypingUser($conversation, Auth::id());
        $this->broadcastTyping($conversation, $typingUser, false);

        return response()->json(['typing' => false]);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Kiểm tra người dùng hiện tại có phải thành viên của nhóm không.
     * Abort 403 nếu conversation không phải loại 'nhom' hoặc user không là thành viên.
     */
    private function authorizeGroupMember(Conversation $conversation): void
    {
        abort_unless(
            $conversation->loai === 'nhom' && $conversation->members()->whereKey(Auth::id())->exists(),
            403
        );
    }

    /**
     * Tạo thông báo tin nhắn mới cho tất cả thành viên nhóm chưa tắt thông báo
     * (trừ người gửi).
     */
    private function notifyUnmutedMembers(Conversation $conversation, int $senderId): void
    {
        // Lấy các thành viên không phải người gửi và chưa tắt thông báo
        $members = $conversation->members()
            ->where('nguoi_dung.id', '!=', $senderId)
            ->wherePivot('tat_thong_bao', false)
            ->get();

        foreach ($members as $member) {
            \App\Models\ThongBao::create([
                'nguoi_dung_id'      => $member->id,
                'nguoi_thuc_hien_id' => $senderId,
                'loai'               => 'tin_nhan_nhom',
                'cuoc_tro_chuyen_id' => $conversation->id,
                'ngay_tao'           => now(),
            ]);
        }
    }

    /**
     * Lấy danh sách user đang gõ phím, bỏ người dùng hiện tại, bỏ các entry đã hết hạn.
     */
    private function activeTypingUsers(Conversation $conversation, int $currentUserId): array
    {
        $users = $this->currentTypingMap($conversation);
        unset($users[$currentUserId]); // Không hiển thị chính mình trong danh sách "đang gõ"

        return array_values($users);
    }

    /**
     * Lưu thông tin typing của user vào cache, kèm thời gian hết hạn 4 giây.
     * Dùng user ID làm key để tránh duplicate khi cùng user gọi nhiều lần.
     */
    private function rememberTypingUser(Conversation $conversation, array $user): void
    {
        $users = $this->currentTypingMap($conversation);
        $users[$user['id']] = array_merge($user, [
            'expires_at' => now()->addSeconds(4)->timestamp, // Tự động hết hạn sau 4 giây
        ]);

        Cache::put($this->typingCacheKey($conversation), $users, now()->addMinutes(5));
    }

    /**
     * Xóa thông tin typing của user khỏi cache khi dừng gõ hoặc sau khi gửi tin nhắn.
     */
    private function forgetTypingUser(Conversation $conversation, int $userId): void
    {
        $users = $this->currentTypingMap($conversation);
        unset($users[$userId]);

        Cache::put($this->typingCacheKey($conversation), $users, now()->addMinutes(5));
    }

    /**
     * Đọc map typing hiện tại từ cache, tự động lọc bỏ các entry đã hết hạn.
     * Trả về mảng keyed theo user ID.
     */
    private function currentTypingMap(Conversation $conversation): array
    {
        $now   = now()->timestamp;
        $users = Cache::get($this->typingCacheKey($conversation), []);

        // Chỉ giữ lại các user có expires_at > thời điểm hiện tại
        return collect($users)
            ->filter(fn ($user) => ($user['expires_at'] ?? 0) > $now)
            ->all();
    }

    /**
     * Tạo cache key cho typing indicator của một conversation.
     * Format: "chat_typing:{conversation_id}"
     */
    private function typingCacheKey(Conversation $conversation): string
    {
        return 'chat_typing:'.$conversation->id;
    }

    /**
     * Tạo mảng thông tin tối giản của user để dùng trong typing indicator.
     * Bao gồm: id, tên hiển thị, chữ cái đầu (initial), URL avatar.
     */
    private function typingUserPayload(User $user): array
    {
        // Ưu tiên tên đăng nhập, fallback sang email, cuối cùng là 'Thanh vien'
        $name = $user->ten_dang_nhap ?: ($user->email ?: 'Thanh vien');

        return [
            'id'         => $user->id,
            'name'       => $name,
            'initial'    => mb_strtoupper(mb_substr($name, 0, 1)), // Chữ cái đầu để hiển thị avatar fallback
            'avatar_url' => $user->anh_dai_dien ? asset('storage/'.$user->anh_dai_dien) : null,
        ];
    }

    /**
     * Broadcast sự kiện typing đến các thành viên khác qua WebSocket.
     * Nếu broadcasting chưa cấu hình (local dev), lỗi sẽ bị bắt và bỏ qua —
     * client sẽ fallback sang HTTP polling để lấy danh sách typing.
     */
    private function broadcastTyping(Conversation $conversation, array $user, bool $typing): void
    {
        try {
            broadcast(new ChatTyping($conversation->id, $user, $typing))->toOthers();
        } catch (\Throwable) {
            // Bỏ qua lỗi broadcast; HTTP polling vẫn đảm bảo tính năng typing indicator hoạt động
        }
    }

    /**
     * Lưu các file đính kèm lên disk và tạo bản ghi media liên kết với tin nhắn.
     *
     * - Mỗi file được đặt tên UUID để tránh trùng lặp
     * - Phân loại file theo MIME type: hinh_anh / video / am_thanh / tap_tin
     * - Bỏ qua file không hợp lệ (upload lỗi, thiếu dữ liệu)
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
                continue; // Bỏ qua file upload bị lỗi
            }

            $mediaType = $this->mediaType($file->getMimeType());
            $extension = $file->getClientOriginalExtension();
            $filename  = Str::uuid().($extension ? '.'.$extension : '');
            $file->move($directory, $filename);

            // Tạo bản ghi media liên kết với tin nhắn
            $message->media()->create([
                'loai'      => $mediaType,
                'duong_dan' => 'uploads/message-media/'.$filename,
            ]);
        }
    }

    /**
     * Xác định loại media dựa trên MIME type.
     *
     * Trả về:
     * - 'hinh_anh' cho image/*
     * - 'video'    cho video/*
     * - 'am_thanh' cho audio/*
     * - 'tap_tin'  cho tất cả loại còn lại (PDF, doc, zip, ...)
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

        return 'tap_tin'; // Mặc định: file thông thường
    }

    /**
     * Xóa tin nhắn — hỗ trợ hai chế độ:
     * - 'ca_nhan' : Chỉ ẩn tin nhắn với người gửi (người khác vẫn thấy)
     * - 'ca_hai'  : Thu hồi hoàn toàn, ẩn với tất cả thành viên
     *
     * Chỉ người gửi mới có quyền xóa tin nhắn của mình.
     */
    public function deleteMessage(Request $request, Message $message)
    {
        $currentUser = Auth::user();

        // Chỉ cho phép người gửi xóa tin nhắn của chính mình
        abort_if($message->nguoi_gui_id !== $currentUser->id, 403);

        // Kiểm tra tin nhắn thuộc về một nhóm mà người dùng là thành viên
        abort_unless(
            $message->conversation->loai === 'nhom' &&
            $message->conversation->members()->whereKey($currentUser->id)->exists(),
            403
        );

        $data = $request->validate([
            'type' => ['required', 'in:ca_nhan,ca_hai'], // Chỉ chấp nhận 2 giá trị hợp lệ
        ]);

        // Cập nhật trường kieu_xoa; formatMessage sẽ dựa vào đây để ẩn nội dung
        $message->update(['kieu_xoa' => $data['type']]);

        return response()->json([
            'message' => $this->formatMessage($message, $currentUser->id),
        ]);
    }

    /**
     * Chuyển đổi model Message thành mảng JSON trả về client.
     *
     * Xử lý các trường hợp ẩn nội dung:
     * - Tin nhắn bị thu hồi cho cả hai (ca_hai): content = null, attachments = []
     * - Tin nhắn bị xóa phía người gửi (ca_nhan): hiển thị rỗng với chính người gửi
     * - Tin nhắn bình thường: trả về đầy đủ nội dung và đính kèm
     */
    private function formatMessage(Message $message, int $currentUserId): array
    {
        $isRecalledForBoth = $message->kieu_xoa === 'ca_hai';                                          // Thu hồi cho tất cả
        $isDeletedForMe    = $message->kieu_xoa === 'ca_nhan' && $message->nguoi_gui_id === $currentUserId; // Chỉ ẩn với người gửi

        return [
            'id'          => $message->id,
            'sender_id'   => $message->nguoi_gui_id,
            'sender_name' => $message->sender?->ten_dang_nhap ?: ($message->sender?->email ?: 'Thanh vien'),
            // Ẩn nội dung nếu bị thu hồi hoặc bị xóa phía người gửi
            'content'     => ($isRecalledForBoth || $isDeletedForMe) ? null : $message->noi_dung,
            // Ẩn đính kèm tương tự
            'attachments' => ($isRecalledForBoth || $isDeletedForMe) ? [] : $message->media->map(fn ($media) => [
                'type' => $media->loai,
                'url'  => asset($media->duong_dan),
                'name' => basename($media->duong_dan),
            ])->values(),
            'time'        => optional($message->ngay_tao)->format('H:i'),
            'is_mine'     => $message->nguoi_gui_id === $currentUserId,  // True nếu tin nhắn do người dùng hiện tại gửi
            'is_recalled' => $isRecalledForBoth,                          // True nếu đã bị thu hồi toàn bộ
            'is_deleted'  => $isDeletedForMe,                             // True nếu chỉ xóa phía người gửi
        ];
    }

    /**
     * Tìm kiếm tin nhắn trong nhóm theo từ khóa.
     *
     * - Chỉ tìm trong tin nhắn có nội dung (text), không tìm trong media
     * - Bỏ qua tin nhắn đã bị thu hồi cho cả hai (ca_hai)
     * - Phân trang 20 kết quả mỗi trang, sắp xếp theo thời gian mới nhất trước
     */
    public function searchMessages(Request $request, Conversation $conversation)
    {
        $this->authorizeGroupMember($conversation);

        $currentUser = Auth::user();
        $data = $request->validate([
            'keyword' => ['required', 'string', 'min:1', 'max:255'],
        ], [
            'keyword.required' => 'Vui lòng nhập từ khóa tìm kiếm.',
            'keyword.min'      => 'Từ khóa phải có ít nhất 1 ký tự.',
        ]);

        $keyword  = trim($data['keyword']);
        $messages = $conversation->messages()
            ->with(['sender', 'media'])
            ->whereNotNull('noi_dung')                           // Chỉ tin nhắn có text
            ->where('noi_dung', 'like', '%'.$keyword.'%')        // Tìm kiếm gần đúng (LIKE)
            ->where(function ($query) {
                // Lấy tin nhắn chưa xóa hoặc chỉ xóa phía cá nhân (không phải thu hồi ca_hai)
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
}