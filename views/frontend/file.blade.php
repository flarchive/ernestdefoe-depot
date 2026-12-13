<div class="container">
    <h1>{{ $file->title }}</h1>
    @if ($file->tagline)
        <p><strong>{{ $file->tagline }}</strong></p>
    @endif
    @if ($category)
        <p><a href="{{ $url('depot.category', ['slug' => $category->slug]) }}">{{ $category->name }}</a>@if ($file->latest) · {{ $file->latest->version }}@endif @if ($file->licence) · {{ $file->licence }}@endif</p>
    @endif
    @foreach ($paragraphs as $paragraph)
        @if (trim($paragraph) !== '')
            <p>{{ $paragraph }}</p>
        @endif
    @endforeach
    @if ($docs)
        <p><a href="{{ $docs }}">{{ $docsLabel }}</a></p>
    @endif
    @if ($install)
        <pre><code>{{ $install }}</code></pre>
    @endif
</div>
