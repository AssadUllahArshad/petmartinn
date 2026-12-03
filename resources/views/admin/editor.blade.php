@extends('layouts.admin')
@section('content')<livewire:admin.record-editor :resource="$resource" :id="$id ?? null" />@endsection
