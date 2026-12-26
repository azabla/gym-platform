@extends('join.layout')

@section('title', __('join.closed_title'))

@section('content')
    <h1>{{ __('join.closed_title') }}</h1>
    <p>{{ $why }}</p>
@endsection
