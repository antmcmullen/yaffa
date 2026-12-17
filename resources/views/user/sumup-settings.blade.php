@extends('template.layouts.page')

@section('title_postfix', __('SumUp import'))

@section('content_container_classes', 'container-md')

@section('content_header', __('SumUp import'))

@section('content')
    <div id="app">
        <sum-up-settings></sum-up-settings>
    </div>
@stop
