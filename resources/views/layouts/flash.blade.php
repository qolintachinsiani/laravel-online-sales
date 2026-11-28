@if (session('success'))
    <div role="status">{{ session('success') }}</div>
@endif

@if (session('error'))
    <div role="alert">{{ session('error') }}</div>
@endif

@if ($errors->any())
    <div role="alert">
        <ul>
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif