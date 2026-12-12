@isset($theme['body_font'])
body,
body *:not(html):not(style):not(br):not(tr):not(code) {
    font-family: {!! $theme['body_font'] !!};
}
@endisset

@isset($theme['heading_font'])
body h1:not(html):not(style):not(br):not(tr):not(code),
body h2:not(html):not(style):not(br):not(tr):not(code),
body h3:not(html):not(style):not(br):not(tr):not(code),
.header a {
    font-family: {!! $theme['heading_font'] !!};
}
@endisset

@isset($theme['text_color'])
body,
h1,
h2,
h3,
p,
.panel-content,
.panel-content p,
.table td {
    color: {{ $theme['text_color'] }};
}
@endisset

@isset($theme['primary_color'])
a,
.header a {
    color: {{ $theme['primary_color'] }};
}

.button-blue,
.button-primary {
    background-color: {{ $theme['primary_color'] }};
    border-bottom: 8px solid {{ $theme['primary_color'] }};
    border-left: 18px solid {{ $theme['primary_color'] }};
    border-right: 18px solid {{ $theme['primary_color'] }};
    border-top: 8px solid {{ $theme['primary_color'] }};
}
@endisset

@isset($theme['accent_color'])
.panel {
    border-left: {{ $theme['accent_color'] }} solid 4px;
}
@endisset

@isset($theme['background_color'])
body,
.wrapper,
.panel-content {
    background-color: {{ $theme['background_color'] }};
}

.body {
    background-color: {{ $theme['background_color'] }};
    border-bottom: 1px solid {{ $theme['background_color'] }};
    border-top: 1px solid {{ $theme['background_color'] }};
}
@endisset

@isset($theme['panel_color'])
.inner-body {
    background-color: {{ $theme['panel_color'] }};
}
@endisset

@isset($theme['border_color'])
.inner-body {
    border-color: {{ $theme['border_color'] }};
}

.subcopy {
    border-top: 1px solid {{ $theme['border_color'] }};
}

.table th {
    border-bottom: 1px solid {{ $theme['border_color'] }};
}
@endisset
