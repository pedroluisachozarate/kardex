@extends('layout')
@section('title','Conectar con Kardex')
@section('content')
<div class="login-card">
    <span class="brand-icon">K</span>
    <h1>No se pudo completar el inicio de sesión</h1>
    <p class="muted">Los cambios guardados en este dispositivo se conservan. Comprueba la conexión e inténtalo de nuevo.</p>
    <a class="button full" href="{{ route('mobile.start') }}">Reintentar</a>
</div>
@endsection
