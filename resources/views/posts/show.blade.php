<x-layout title="Post" :refresh="$post->isBusy()">

    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div class="flex items-center gap-3">
            <h1 class="text-2xl font-semibold">Post #{{ $post->id }}</h1>
            <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $post->status->color() }}">{{ $post->status->label() }}</span>
        </div>
        <div class="flex gap-2">
            @php($postLinks = $post->targets->pluck('permalink')->filter()->values())
            @if ($postLinks->isNotEmpty())
                <button type="button" data-open-all='@json($postLinks)'
                        class="rounded-md bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-700">
                    Open all posts ({{ $postLinks->count() }})
                </button>
            @endif
            @if ($post->isEditable())
                <a href="{{ route('posts.edit', $post) }}" class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">✏️ Edit</a>
            @endif
            @if ($post->targets->contains(fn ($target) => $target->status === \App\Enums\TargetStatus::Failed) && ! $post->isBusy())
                <form method="POST" action="{{ route('posts.retry', $post) }}">
                    @csrf
                    <button class="rounded-md bg-amber-500 px-3 py-2 text-sm font-medium text-white hover:bg-amber-600">Retry failed</button>
                </form>
            @endif
            @if ($post->status === \App\Enums\PostStatus::Scheduled)
                <form method="POST" action="{{ route('posts.cancel', $post) }}" data-confirm="Cancel this scheduled post? You can edit and schedule it again later." onsubmit="return confirm(this.dataset.confirm)">
                    @csrf
                    <button class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel schedule</button>
                </form>
            @endif
            <form method="POST" action="{{ route('posts.destroy', $post) }}"
                  data-confirm="{{ $post->isBusy() ? 'This post is being published right now. Delete it and stop the rest? Accounts that already got it keep it.' : 'Delete this post from the app? It stays on the social networks.' }}"
                  onsubmit="return confirm(this.dataset.confirm)">
                @csrf @method('DELETE')
                <button class="rounded-md border border-red-200 bg-white px-3 py-2 text-sm font-medium text-red-600 hover:bg-red-50">🗑️ Delete</button>
            </form>
        </div>
    </div>

    @if ($post->status === \App\Enums\PostStatus::AwaitingApproval)
        <div class="mb-6 rounded-xl border border-yellow-200 bg-yellow-50 px-5 py-4 text-sm text-yellow-900">
            <div class="font-semibold">🎬 New video from the video styler, waiting for your approval</div>
            <div class="mt-1">Watch it, fix the caption, tick the Pages and channels, then choose <em>Publish now</em>.</div>
            <a href="{{ route('posts.edit', $post) }}" class="mt-3 inline-block rounded-md bg-indigo-600 px-3 py-2 font-medium text-white hover:bg-indigo-700">Review and publish</a>
        </div>
    @endif

    @if ($post->option('link'))
        <div class="mb-6 rounded-xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-700">
            <div class="font-semibold">🔗 Shared link (Facebook)</div>
            <a href="{{ $post->option('link') }}" target="_blank" rel="noopener" class="mt-1 block truncate text-indigo-600 hover:underline">{{ $post->option('link') }}</a>
        </div>
    @endif

    @if ($post->option('import_url'))
        <div @class([
            'mb-6 rounded-xl border px-5 py-4 text-sm',
            'border-purple-200 bg-purple-50 text-purple-900' => $post->status === \App\Enums\PostStatus::Preparing,
            'border-slate-200 bg-white text-slate-700' => $post->status !== \App\Enums\PostStatus::Preparing,
        ])>
            @if ($post->status === \App\Enums\PostStatus::Preparing)
                <div class="font-semibold">⏳ Downloading the video… this page refreshes by itself.</div>
                <div class="mt-1">When the download finishes, the video is published to the selected accounts automatically.</div>
            @else
                <div class="font-semibold">🎬 Video taken from a link</div>
            @endif
            <a href="{{ $post->option('import_url') }}" target="_blank" rel="noopener" class="mt-1 block truncate text-indigo-600 hover:underline">{{ $post->option('import_url') }}</a>
        </div>
    @endif

    @if (session('live_updates'))
        <div class="mb-6 rounded-lg border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900">
            ✏️ Sending the changes to {{ session('live_updates') }} published post(s) on Facebook/YouTube. Refresh in a minute to see the result next to each account.
        </div>
    @endif

    @php($facebookLinks = $post->targets->filter(fn ($target) => $target->permalink && $target->socialAccount->platform === \App\Enums\Platform::Facebook)->pluck('permalink')->values())
    @if ($facebookLinks->isNotEmpty())
        <div class="mb-6 flex flex-col gap-4 rounded-xl border border-blue-200 bg-blue-50 px-5 py-4 sm:flex-row sm:items-center">
            <div class="min-w-0 flex-1 text-sm text-blue-900">
                <div class="font-semibold">🏷️ Tag yourself on these posts</div>
                <div class="mt-1 text-blue-800">
                    Facebook does not let apps tag people, so it takes a few seconds per post:
                    click <strong>Tag me</strong> → on Facebook click <strong>⋯</strong> → <strong>Edit post</strong> →
                    <strong>Tag people</strong> 🏷️ → choose your name → <strong>Save</strong>.
                </div>
            </div>
            <button type="button" data-open-all='@json($facebookLinks)'
                    class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-blue-700">
                🏷️ Tag me on all ({{ $facebookLinks->count() }})
            </button>
        </div>
    @endif

    <div data-popup-warning class="mb-6 hidden rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
        Your browser blocked some tabs. Click the pop-up icon at the right end of the address bar, choose
        <strong>Always allow pop-ups from this site</strong>, then click the button again. You can also use the <strong>View post</strong> links below.
    </div>

    <div class="grid grid-cols-1 gap-6 md:grid-cols-3">
        <section class="space-y-3 rounded-lg border border-gray-200 bg-white p-6 md:col-span-1">
            @if ($post->hasMedia())
                @if ($post->isVideo())
                    <video src="{{ $post->mediaUrl() }}" @if ($post->hasThumbnail()) poster="{{ $post->thumbnailUrl() }}" @endif controls class="w-full rounded-md"></video>
                @else
                    @if (count($post->photoPaths()) > 1)
                        <div class="grid grid-cols-2 gap-2">
                            @foreach ($post->photoUrls() as $photoUrl)
                                <img src="{{ $photoUrl }}" alt="" class="aspect-square w-full rounded-md object-cover">
                            @endforeach
                        </div>
                    @else
                        <img src="{{ $post->mediaUrl() }}" alt="" class="w-full rounded-md">
                    @endif
                @endif
            @endif
            @if ($post->title)
                <div class="font-medium">{{ $post->title }}</div>
            @endif
            <p class="text-sm whitespace-pre-line text-gray-700">{{ $post->caption }}</p>
            <dl class="space-y-1 border-t border-gray-100 pt-3 text-xs text-gray-500">
                <div>Created: <x-local-time :time="$post->created_at" /></div>
                @if ($post->scheduled_at)
                    <div>Scheduled for: <x-local-time :time="$post->scheduled_at" /></div>
                @endif
                <div>Gap between accounts: {{ $post->stagger_seconds }} seconds</div>
                @if ($post->usesShareMode())
                    <div>Share mode: other Pages share the post of <strong>{{ $post->shareFromAccount?->name ?? 'the main Page' }}</strong></div>
                @endif
                @if ($post->option('location_id'))
                    <div>Location ID: {{ $post->option('location_id') }}</div>
                @endif
            </dl>
        </section>

        <section class="overflow-hidden rounded-lg border border-gray-200 bg-white md:col-span-2">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-4 py-3">Account</th>
                        <th class="px-4 py-3">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($post->targets as $target)
                        <tr>
                            <td class="px-4 py-3">
                                <div class="font-medium">{{ $target->socialAccount->name }}</div>
                                <div class="text-xs text-gray-500">
                                    {{ $target->socialAccount->platform->label() }}
                                    @if ($post->usesShareMode() && $target->social_account_id === $post->share_from_account_id)
                                        · <span class="font-medium text-indigo-600">Main Page</span>
                                    @elseif ($target->isShare())
                                        · Shares the main post
                                    @endif
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $target->status->color() }}">{{ $target->status->label() }}</span>
                                @if ($target->published_at)
                                    <div class="mt-1 text-xs text-gray-500">
                                        <x-local-time :time="$target->published_at" />
                                        @if ($target->permalink)
                                            · <a href="{{ $target->permalink }}" target="_blank" rel="noopener" class="font-medium text-indigo-600 hover:underline">View post ↗</a>
                                            @if ($target->socialAccount->platform === \App\Enums\Platform::Facebook)
                                                · <a href="{{ $target->permalink }}" target="_blank" rel="noopener" class="font-medium text-blue-700 hover:underline">🏷️ Tag me</a>
                                            @endif
                                        @endif
                                    </div>
                                @endif
                                @if ($target->error)
                                    <div class="mt-1 text-xs text-red-600">{{ $target->error }}</div>
                                @endif
                                @if ($target->status === \App\Enums\TargetStatus::Failed)
                                    <form method="POST" action="{{ route('post-targets.retry', $target) }}" class="mt-1.5">
                                        @csrf
                                        <button class="rounded-md bg-white px-2.5 py-1 text-xs font-medium text-indigo-700 shadow-sm ring-1 ring-indigo-200 hover:bg-indigo-50">↻ Retry this one</button>
                                    </form>
                                @endif
                                @if ($liveUpdate = $target->state['live_update'] ?? null)
                                    <div @class(['mt-1 text-xs', 'text-green-700' => $liveUpdate['ok'], 'text-red-600' => ! $liveUpdate['ok']])>
                                        ✏️ {{ $liveUpdate['ok'] ? 'Edit sent:' : 'Edit failed:' }} {{ $liveUpdate['message'] }}
                                    </div>
                                @endif
                                @if ($target->state['thumbnail_error'] ?? null)
                                    <div class="mt-1 text-xs text-amber-700">{{ $target->state['thumbnail_error'] }}</div>
                                @endif
                                @if ($target->status === \App\Enums\TargetStatus::Manual)
                                    {{-- YouTube photo posts have no API: everything ready to post by hand --}}
                                    <div class="mt-2 space-y-2 rounded-lg border border-sky-200 bg-sky-50 p-3 text-xs text-sky-900">
                                        <div class="rounded-md bg-white p-2 ring-1 ring-sky-200">
                                            <div class="mb-1.5 font-semibold text-slate-800">⚡ Want it fully automatic?</div>
                                            <div class="flex flex-wrap gap-2">
                                                @foreach (['shorts' => '📱 Upload as Shorts', 'video' => '🖥️ Upload as regular video'] as $format => $label)
                                                    <form method="POST" action="{{ route('posts.youtube-video', $post) }}">
                                                        @csrf
                                                        <input type="hidden" name="format" value="{{ $format }}">
                                                        <button class="rounded-md bg-indigo-600 px-2.5 py-1.5 font-medium text-white hover:bg-indigo-700">{{ $label }}</button>
                                                    </form>
                                                @endforeach
                                            </div>
                                            <div class="mt-1 text-slate-500">A slideshow video is made from the photos and uploaded to every YouTube channel here.</div>
                                        </div>
                                        <div class="font-semibold">Or post the photos yourself in 3 steps (YouTube has no API for photo posts):</div>
                                        <div class="flex flex-wrap gap-2">
                                            <a href="{{ route('posts.photos', $post) }}" class="rounded-md bg-white px-2.5 py-1.5 font-medium shadow-sm ring-1 ring-sky-200 hover:bg-sky-100">1. ⬇️ Download photos ({{ count($post->photoPaths()) }})</a>
                                            <button type="button" data-copy="{{ $post->captionFor($target->socialAccount->platform) }}" class="rounded-md bg-white px-2.5 py-1.5 font-medium shadow-sm ring-1 ring-sky-200 hover:bg-sky-100">2. 📋 Copy caption</button>
                                            <a href="https://www.youtube.com/channel/{{ $target->socialAccount->platform_account_id }}/posts" target="_blank" rel="noopener" class="rounded-md bg-red-600 px-2.5 py-1.5 font-medium text-white hover:bg-red-700">3. ↗ Open channel posts</a>
                                        </div>
                                        <div class="text-sky-800">On YouTube: paste the caption, click 🖼️ <em>Image</em>, add the photos, then <strong>Post</strong>.</div>
                                        <form method="POST" action="{{ route('post-targets.mark-posted', $target) }}" class="flex flex-wrap items-center gap-2">
                                            @csrf
                                            <input name="permalink" type="url" placeholder="Link of the YouTube post (optional)" class="min-w-0 flex-1 rounded-md border border-sky-200 bg-white px-2 py-1.5">
                                            <button class="rounded-md bg-sky-700 px-2.5 py-1.5 font-medium text-white hover:bg-sky-800">✓ Mark as posted</button>
                                        </form>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    </div>
</x-layout>
