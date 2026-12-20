@php($manage = route('communities.manage', $board['slug']))
<section id="manage" class="mf-board-stack">
    <h2>Manage community</h2>
    <details class="mf-board-card">
        <summary>Edit homepage and resources</summary>
        <form action="{{ $manage }}" class="mf-account-form mf-board-form" method="POST">
            <x-community-account />
            <input type="hidden" name="section" value="profile">
            <label>Description<textarea name="description" rows="3" maxlength="4000">{{ $board['description'] }}</textarea></label>
            <label>Pinned welcome<textarea name="welcome" rows="3" maxlength="2000">{{ $board['welcome'] }}</textarea></label>
            <label>Community rules<textarea name="rules" rows="3" maxlength="4000">{{ $board['rules'] }}</textarea></label>
            <p>Clear both fields to remove a resource.</p>
            @for ($i = 0; $i < 5; $i++)
                <div class="mf-resource-fields">
                    <label>Resource {{ $i + 1 }} name<input name="resources[{{ $i }}][label]" value="{{ $board['resources'][$i]['label'] ?? '' }}" maxlength="100"></label>
                    <label>Resource {{ $i + 1 }} URL<input name="resources[{{ $i }}][url]" type="url" value="{{ $board['resources'][$i]['url'] ?? '' }}" maxlength="2048"></label>
                </div>
            @endfor
            <button type="submit" class="mf-button mf-primary">Save homepage</button>
        </form>
    </details>
    <details class="mf-board-card">
        <summary>Manage sphere placements</summary>
        <p>Removing a placement only removes this community from that sphere.</p>
        @foreach ($board['placements'] as $placement)
            <form action="{{ $manage }}" method="POST" class="mf-board-actions">
                <x-community-account />
                <input type="hidden" name="section" value="remove">
                <button name="placement" value="{{ $placement['id'] }}" class="mf-button mf-secondary">Remove from {{ $placement['sphere']['name'] }}</button>
            </form>
        @endforeach
        @if ($board['available_spheres'])
            <form action="{{ $manage }}" method="POST" class="mf-account-form mf-board-form">
                <x-community-account />
                <input type="hidden" name="section" value="add">
                <label>List in another sphere
                    <select name="sphere" required>
                        @foreach ($board['available_spheres'] as $choice)<option value="{{ $choice['slug'] }}">{{ $choice['name'] }}</option>@endforeach
                    </select>
                </label>
                <button type="submit" class="mf-button mf-secondary">Add placement</button>
            </form>
        @endif
    </details>
    @if ($board['can_create_sub_sphere'])
        <details class="mf-board-card">
            <summary>Start a sub-sphere</summary>
            <p>Create a linked public community with its own members, rules and discussions. Recent conversations will also appear here.</p>
            <form class="mf-account-form mf-board-form" action="{{ route('communities.sub', $board['slug']) }}" method="POST">
                <x-community-account />
                <label>Sub-sphere name<input name="name" maxlength="120" required></label>
                <label>Description<textarea name="description" rows="3" maxlength="4000"></textarea></label>
                <button class="mf-button mf-primary" type="submit">Create sub-sphere</button>
            </form>
        </details>
    @endif
    <details class="mf-board-card">
        <summary>Manage members and roles</summary>
        <form action="{{ $manage }}" method="POST" class="mf-account-form mf-board-form">
            <x-community-account />
            <input type="hidden" name="section" value="members">
            <label>Exact username<input name="username" required maxlength="255"></label>
            <label>Membership action
                <select name="operation" required>
                    <option value="">Choose an action</option>
                    @if ($board['is_private'])
                        <option value="invite">Invite to join</option>
                        <option value="remove">Revoke invitation or membership</option>
                    @endif
                    <option value="moderator">Make a member a moderator</option>
                    <option value="member">Return a moderator to member</option>
                </select>
            </label>
            <button type="submit" class="mf-button mf-secondary">Update member</button>
        </form>
    </details>
</section>
