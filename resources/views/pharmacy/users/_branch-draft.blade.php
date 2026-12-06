<div class="mt-5 rounded-2xl border border-slate-200 bg-white p-6">
    <h2 class="text-lg font-bold">{{ __('branches.draft') }}</h2>
    <p class="mt-1 text-sm text-slate-500">{{ __('branches.draft_help') }}</p>
    <form method="POST" action="{{ route('pharmacy.branches.draft', $user) }}" class="mt-4 space-y-3" x-data="{mode: @js(old('mode', $branchDraft?->mode ?? 'all'))}">
        @csrf
        <label><input type="radio" name="mode" value="all" x-model="mode"> {{ __('branches.all') }}</label>
        <label><input type="radio" name="mode" value="assigned" x-model="mode"> {{ __('branches.assigned') }}</label>
        <div class="grid gap-2 sm:grid-cols-2" x-show="mode === 'assigned'">
        @foreach($branchChoices as $branch)
            <label><input type="checkbox" name="branch_ids[]" value="{{ $branch->id }}" :disabled="mode !== 'assigned'" @checked(in_array($branch->id, old('branch_ids', json_decode($branchDraft?->branch_ids ?? '[]', true)), true))> {{ $branch->name }}</label>
        @endforeach
        </div>
        @foreach($errors->get('branch_ids*') as $messages) @foreach($messages as $message)<p class="text-sm text-red-700">{{ $message }}</p>@endforeach @endforeach
        <button class="rounded-xl bg-blue-700 px-4 py-2 text-white">{{ __('branches.save_draft') }}</button>
    </form>
</div>
