<div class="container">
    <h1>{{ $heading }}</h1>
    @if ($intro)
        <p>{{ $intro }}</p>
    @endif
    @if ($categories->isNotEmpty())
        <ul>
            @foreach ($categories as $category)
                <li><a href="{{ $url('depot.category', ['slug' => $category->slug]) }}">{{ $category->name }}</a>@if ($category->description): {{ $category->description }}@endif</li>
            @endforeach
        </ul>
    @endif
    <ul>
        @foreach ($files as $file)
            <li><a href="{{ $url('depot.file', ['slug' => $file->slug]) }}">{{ $file->title }}</a>@if ($file->tagline): {{ $file->tagline }}@endif</li>
        @endforeach
    </ul>
</div>
