<x-search-layout :title="$board['name'].' — Edit appearance'" :home="true">
    @php
        $action = route('communities.appearance.update', $board['slug']);
        $live = $history[0]['revision'] ?? 0;
    @endphp
    <main class="mf-page mf-boards mf-dash mf-board-stack mf-appearance" id="main" tabindex="-1">
        <div class="mf-nav-heading">
            <div>
                <p class="mf-eyebrow">Community owner · {{ $board['name'] }}</p>
                <h1>Edit appearance</h1>
            </div>
            <a class="mf-text-link" href="{{ route('communities.show', $board['slug']) }}">Open live community →</a>
        </div>
        @if (!empty($fallback))
            <p role="alert">The latest design is no longer supported. The editor shows the default layout. Save a new draft or restore an earlier version.</p>
        @endif
        <div class="mf-dash-editor">
            <form action="{{ $action }}" method="POST" class="mf-board-stack" id="design">
                <x-community-account />
                @method('PUT')
                <input type="hidden" name="revision" value="{{ $revision }}">
                <input type="hidden" name="preset" value="{{ $draft['preset'] }}">
                <section class="mf-board-card">
                    <h2>{{ ucfirst($draft['preset']) }} design</h2>
                    <div class="mf-account-form mf-board-form">
                        <div class="mf-ref-fields">
                            @foreach (\App\Support\BoardTheme::OPTIONS as $key => $choices)
                                <label>{{ ucfirst($key) }}
                                    <select name="{{ $key }}">
                                        @foreach ($choices as $value => $label)
                                            <option value="{{ $value }}" @selected($draft[$key] === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endforeach
                            <label>Monogram<input name="mark" maxlength="3" value="{{ $draft['mark'] ?? '' }}" placeholder="1–3 letters or digits"></label>
                        </div>
                    </div>
                </section>
                <section class="mf-board-card">
                    <h2>Arrange widgets</h2>
                    <p>Choose a column and position. Center widgets appear above the feed and come first on mobile. About, Resources and Sub-spheres are always available.</p>
                    <x-widget-controls :layout="$draft['layout']" :widgets="\App\Support\BoardTheme::WIDGETS" :required="\App\Support\BoardTheme::REQUIRED" />
                </section>
                <details class="mf-board-card">
                    <summary>Advanced HTML and CSS</summary>
                    <p>Add a custom panel in any column. Styles apply only to your panel. Leave the HTML blank to omit it.</p>
                    <div class="mf-account-form mf-board-form">
                        <label>Panel HTML<textarea name="html" rows="7" maxlength="5000" spellcheck="false" placeholder="&lt;h2 class=&quot;intro&quot;&gt;Field notes&lt;/h2&gt;">{{ $draft['html'] ?? '' }}</textarea></label>
                        <label>Panel CSS<textarea name="css" rows="5" maxlength="3000" spellcheck="false" placeholder=".intro { color: #185340; padding: 12px; }">{{ $draft['css'] ?? '' }}</textarea></label>
                    </div>
                    <p>Use paired section, div, h2, h3, p, span, strong, em, small, ul, ol or li tags. One optional lowercase <code>class="intro"</code> per tag. Insert <code>@{{name}}</code>, <code>@{{members}}</code>, <code>@{{description}}</code> or <code>@{{welcome}}</code> for live board details.</p>
                    <p>Style a tag or a single class. Use six-digit hex colors for color, background-color and border-color. Text contrast must be at least 4.5:1. Use text-align, font-family (serif, sans-serif, system-ui, monospace), font-weight, font-style, font-size (14–42px), border-style, border-width (1–5px), padding, margin-top or border-radius (0–32px).</p>
                </details>
                <button class="mf-button mf-primary" name="action" value="save">Save draft and preview</button>
            </form>
            <aside class="mf-board-stack">
                <section class="mf-board-card">
                    <h2>Start from a template</h2>
                    <p>Replaces the saved draft, including any custom panel. The published theme stays live until you publish.</p>
                    <form action="{{ $action }}" method="POST" class="mf-board-form mf-account-form">
                        <x-community-account />
                        @method('PUT')
                        <input type="hidden" name="revision" value="{{ $revision }}">
                        <label>Template
                            <select name="preset">
                                @foreach (\App\Support\BoardTheme::PRESETS as $preset)
                                    <option value="{{ $preset }}" @selected($draft['preset'] === $preset)>{{ $preset === 'bulletin' ? 'Bulletin board' : ucfirst($preset) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button class="mf-button mf-secondary" name="action" value="preset">Use template as draft</button>
                    </form>
                </section>
                <section class="mf-board-card">
                    <h2>Published versions</h2>
                    <p>{{ $live ? 'Version '.$live.' is live.' : 'Using the default community view.' }}</p>
                    <a class="mf-text-link" href="#preview">View saved preview ↓</a>
                    @if (count($history) > 1)
                        <p>Restoring publishes a new version and replaces the current draft.</p>
                        @foreach (array_slice($history, 1) as $version)
                            <form action="{{ $action }}" method="POST">
                                <x-community-account />
                                @method('PUT')
                                <input type="hidden" name="revision" value="{{ $revision }}">
                                <input type="hidden" name="version" value="{{ $version['revision'] }}">
                                <p class="mf-muted">{{ $version['created_at'] }} UTC</p>
                                <button class="mf-text-link" name="action" value="restore">Restore version {{ $version['revision'] }}</button>
                            </form>
                        @endforeach
                    @endif
                </section>
            </aside>
        </div>
        <section class="mf-board-card" id="preview">
            <div class="mf-nav-heading">
                <div>
                    <p class="mf-eyebrow">{{ $revision > $live ? 'Saved draft · '.$revision : 'Current appearance' }}</p>
                    <h2>Responsive preview</h2>
                </div>
                <a class="mf-text-link" href="#design">Edit design ↑</a>
            </div>
            <p>Check the saved version before publishing. The preview shows the current feed with interaction disabled.</p>
            <div class="mf-theme-preview" role="group" aria-label="Preview size">
                <input id="fit" type="radio" name="width" checked><label for="fit">Fit</label>
                <input id="wide" type="radio" name="width"><label for="wide">Desktop</label>
                <input id="narrow" type="radio" name="width"><label for="narrow">Mobile</label>
                <div>
                    <iframe sandbox="allow-same-origin" data-design-preview title="Community design preview" src="{{ route('communities.appearance.preview', ['slug' => $board['slug'], 'revision' => $revision]) }}"></iframe>
                </div>
            </div>
            @if ($revision > $live && empty($fallback))
                <form action="{{ $action }}" method="POST">
                    <x-community-account />
                    @method('PUT')
                    <input type="hidden" name="revision" value="{{ $revision }}">
                    <button class="mf-button mf-primary" name="action" value="publish">Publish saved draft</button>
                </form>
            @endif
        </section>
    </main>
</x-search-layout>
