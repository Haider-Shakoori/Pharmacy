@php($editing = isset($user))
<form method="POST" action="{{ $editing ? route('pharmacy.users.update', $user) : route('pharmacy.users.store') }}" class="space-y-5">
    @csrf
    @if($editing) @method('PUT') @endif
    <p class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Assign only the roles required for this user's work. Deactivating a user may prevent their next login.</p>
    <div class="grid gap-4 sm:grid-cols-2">
        <label class="block"><span class="text-sm font-semibold">{{ __('branch_access.name') }}</span><input name="name" value="{{ old('name', $user->name ?? '') }}" required class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2.5">@error('name')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
        <label class="block"><span class="text-sm font-semibold">{{ __('branch_access.email') }}</span><input type="email" name="email" autocomplete="email" value="{{ old('email', $user->email ?? '') }}" required class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2.5">@error('email')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
        <label class="block sm:col-span-2"><span class="text-sm font-semibold">{{ __('branch_access.password') }} {{ $editing ? '('.__('branch_access.keep_password').')' : '' }}</span><input type="password" name="password" autocomplete="new-password" {{ $editing ? '' : 'required' }} class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2.5">@error('password')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
    </div>
    <fieldset><legend class="text-sm font-semibold">{{ __('branch_access.roles') }}</legend><div class="mt-2 grid gap-2 sm:grid-cols-2">@foreach($roles as $role)<label class="flex items-center gap-2 rounded-xl border border-slate-200 px-3 py-2"><input type="checkbox" name="role_ids[]" value="{{ $role->id }}" @checked(in_array($role->id, old('role_ids', isset($user) ? $user->roles->pluck('id')->all() : []), true))>{{ $role->name }}</label>@endforeach</div>@error('role_ids')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</fieldset>
    @if(auth()->user()->hasPermission('branches.assign_users') && (!$editing || config('branch_access.assignment_enabled') || ($user->branch_access_restricted ?? false)))
    <fieldset class="rounded-xl border border-slate-200 p-4" x-data="{restricted:@js((bool) old('branch_access_restricted', $user->branch_access_restricted ?? !auth()->user()->hasPermission('branches.assign_all')))}">
        <legend class="text-sm font-semibold">{{ __('branch_access.heading') }}</legend>
        <input type="hidden" name="branch_access_restricted" value="0">
        <label class="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" name="branch_access_restricted" value="1" x-model="restricted" @disabled(!auth()->user()->hasPermission('branches.assign_all'))>@if(!auth()->user()->hasPermission('branches.assign_all'))<input type="hidden" name="branch_access_restricted" value="1">@endif{{ __('branch_access.restrict') }}</label>
        <p class="mt-2 text-xs text-slate-500">{{ __('branch_access.help') }}</p>
        <p x-show="restricted" class="mt-2 rounded-lg bg-amber-50 p-2 text-xs text-amber-900">{{ __('branch_access.web_only') }}</p>
        <div x-show="restricted" class="mt-3 grid gap-2 sm:grid-cols-2">
            @foreach($branches as $branch)
                <label class="flex items-center gap-2 rounded-lg border px-3 py-2"><input type="checkbox" name="branch_ids[]" value="{{ $branch->id }}" :disabled="!restricted" @checked(in_array($branch->id, old('branch_ids', isset($user) ? $user->branches->pluck('id')->all() : []), true))>{{ $branch->name }}</label>
            @endforeach
        </div>
        @error('branch_access_restricted')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
        @error('branch_ids')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
        @error('branch_ids.*')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
    </fieldset>
    @else
        <div class="rounded-xl border border-slate-200 p-4"><p class="text-sm font-semibold">{{ __('branch_access.heading') }}: {{ __('branch_access.all_branches') }}</p><p class="mt-1 text-xs text-slate-500">{{ __('branch_access.existing_guard') }}</p></div>
    @endif
    <label class="flex items-center gap-2 text-sm font-semibold"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $user->is_active ?? true))> {{ __('branch_access.active_user') }}</label>
    @error('is_active')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
    <button class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white">{{ $editing ? __('branch_access.save_user') : __('branch_access.create_user') }}</button>
</form>
