<div class="space-y-2 text-sm" data-ticket-conversation>
    @foreach ($getRecord()->visibleComments()->get() as $comment)
        <div class="break-words leading-relaxed" data-ticket-comment>
            <strong>{{ $comment->author?->name ?? 'Sistem' }}:</strong>
            <span class="whitespace-pre-wrap">{{ $comment->body }}</span>
            <span class="text-gray-500">({{ $comment->created_at?->format('d M Y H:i') ?? '-' }}{{ $comment->is_internal ? ' · Internal' : '' }})</span>
            @foreach ($comment->attachments as $attachment)
                <span aria-hidden="true"> — </span><a
                    href="{{ $attachment->preview_url }}"
                    title="{{ $attachment->original_name }}"
                    class="font-semibold text-primary-600 hover:underline"
                >Lampiran{{ $comment->attachments->count() > 1 ? ' '.$loop->iteration : '' }}</a>
            @endforeach
        </div>
    @endforeach
</div>
