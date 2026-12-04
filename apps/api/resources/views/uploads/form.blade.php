@extends('oauth.layout')

@section('title', 'Upload a file')

@section('content')
    <h1>Upload a file for your AI assistant</h1>
    @if ($upload)
        <p class="sub">
            Your assistant asked for <b>{{ $upload->filename }}</b>
            (an email attachment, deleted 7 days after upload).
            Pick the file, upload it, then go back to the chat and say it is done.
        </p>
    @endif

    @if (! empty($error) || $errors->any())
        <div class="error">{{ $error ?? $errors->first() }}</div>
    @endif

    @if ($upload)
        <form method="POST" enctype="multipart/form-data">
            @csrf
            <p class="label">File (max {{ $maxMb }} MB)</p>
            <input type="file" name="file" required
                   style="width:100%;margin:0 0 20px;font:inherit;font-size:13.5px;color:var(--text)">
            <button type="submit" class="btn-primary">Upload</button>
        </form>
    @else
        <p class="sub">Go back to your assistant and ask it to start the upload again.</p>
    @endif
@endsection
