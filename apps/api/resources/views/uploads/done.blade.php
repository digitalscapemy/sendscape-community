@extends('oauth.layout')

@section('title', 'Uploaded')

@section('content')
    <h1>Uploaded</h1>
    <p class="sub">
        <b>{{ $upload->filename }}</b> is on Sendscape. Go back to your AI assistant and tell it the upload is done.
    </p>
@endsection
