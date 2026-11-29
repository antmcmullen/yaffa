@extends('template.layouts.page')

@section('title_postfix', __('Auditor settings'))

@section('content_container_classes', 'container-md')

@section('content_header', __('Auditor settings'))

@section('content')
    <div id="app">
        <auditor-settings></auditor-settings>
    </div>
@stop
