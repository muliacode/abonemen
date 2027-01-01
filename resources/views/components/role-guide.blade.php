@props(['roles', 'id'])

{{-- What each role may do, in one plain sentence apiece, shown wherever a role is chosen. --}}
<dl id="{{ $id }}" class="space-y-1 text-sm" data-test="role-guide">
    @foreach ($roles as $role)
        <div>
            <dt class="inline font-medium text-ink">{{ $role->label() }}:</dt>
            <dd class="inline text-muted">{{ $role->description() }}</dd>
        </div>
    @endforeach
</dl>
