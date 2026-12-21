<!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><meta name="csrf-token" content="{{ csrf_token() }}"><meta name="viewport" content="width=device-width, initial-scale=1"><title>@yield('title','Kardex') · Gestión de mantenimiento</title>@php
$cssManifest = json_decode(@file_get_contents(public_path('css/kardex.bundle.manifest.json')) ?: '[]', true);
$useCssBundle = is_file(public_path('css/kardex.bundle.min.css')) && $cssManifest === [hash_file('sha256',public_path('css/kardex.css')),hash_file('sha256',public_path('css/kardex-theme.css'))];
@endphp
@if($useCssBundle)<link rel="stylesheet" href="{{ asset('css/kardex.bundle.min.css') }}?v={{ filemtime(public_path('css/kardex.bundle.min.css')) }}">@else<link rel="stylesheet" href="{{ asset('css/kardex.css') }}?v={{ filemtime(public_path('css/kardex.css')) }}">@endif
<script src="{{ asset('js/kardex.js') }}?v={{ filemtime(public_path('js/kardex.js')) }}" defer></script>@unless(request()->routeIs('login'))<script src="{{ asset('vendor/sweetalert2/sweetalert2.all.min.js') }}" defer></script><script src="{{ asset('js/kardex-alerts.js') }}?v={{ filemtime(public_path('js/kardex-alerts.js')) }}" defer></script>@endunless@unless($useCssBundle)<link rel="stylesheet" href="{{ asset('css/kardex-theme.css') }}?v={{ filemtime(public_path('css/kardex-theme.css')) }}">@endunless@livewireStyles
@if(session('native_app_state') || config('mobile.enabled'))<link rel="stylesheet" href="{{ asset('css/native-shell.css') }}?v={{ filemtime(public_path('css/native-shell.css')) }}">@endif

<link rel="stylesheet" href="{{ asset('css/kardex-editor.css') }}?v={{ hash_file('sha256', public_path('css/kardex-editor.css')) }}"><script src="{{ asset('js/dashboard-calendar.js') }}?v={{ filemtime(public_path('js/dashboard-calendar.js')) }}"></script></head>
<body @if(auth()->user()?->role === 'admin') data-admin-online @endif data-workspace-user="{{ auth()->id() }}" @if(config('mobile.enabled') && auth()->check()) data-device="{{ config('mobile.desktop_runtime') ? 'desktop' : 'android' }}" @endif x-data="{ mobileMenu: false }" @keydown.escape.window="mobileMenu = false">
@auth
<header class="mobile-appbar"><a class="brand" href="{{ route('dashboard') }}"><span class="brand-icon">K</span> Kardex</a><button class="menu-toggle" type="button" @click="mobileMenu = !mobileMenu" :aria-expanded="mobileMenu" aria-controls="app-navigation" aria-label="Abrir menú"><x-icon name="menu"/>Menú</button></header><button x-cloak x-show="mobileMenu" class="nav-scrim" @click="mobileMenu = false" aria-label="Cerrar menú"></button><aside id="app-navigation" class="sidebar" x-trap.inert.noscroll="mobileMenu" :class="{ 'is-open': mobileMenu }"><button type="button" class="mobile-nav-close" @click="mobileMenu = false" aria-label="Cerrar navegación"><x-icon name="close"/></button><a class="brand" href="{{ route('dashboard') }}"><span class="brand-icon">K</span> kardex<span class="brand-dot">.</span></a><p class="nav-caption">GESTIÓN DE MANTENIMIENTO</p><nav @click="if ($event.target.closest('a')) mobileMenu = false"><a class="{{ request()->routeIs('dashboard')?'active':'' }}" href="{{ route('dashboard') }}">◫ &nbsp; Resumen</a>@if(auth()->user()->role!=='admin')<a class="{{ request()->routeIs('projects.*') || request()->routeIs('interventions.*') ? 'active' : '' }}" href="{{ route('projects.index') }}"><x-icon name="file"/> &nbsp; Mis proyectos</a>@endif@if(auth()->user()->role==='admin')<a class="{{ request()->routeIs('administration', 'projects.show')?'active':'' }}" href="{{ route('administration') }}">⚙ &nbsp; Administración</a>@endif<a data-online-only href="{{ route('password.edit') }}">○ &nbsp; Mi contraseña</a></nav>
@if(config('mobile.enabled'))<button type="button" class="button secondary" data-device-clean><x-icon name="trash"/>Liberar espacio</button>@endif<div class="account"><span class="avatar">{{ mb_substr(auth()->user()->name,0,1) }}</span><div><strong>{{ auth()->user()->name }}</strong><small>{{ ucfirst(auth()->user()->role) }}</small></div><form method="POST" action="{{ route('logout') }}">@csrf<button class="text-button" title="Cerrar sesión"><x-icon name="login"/>Salir</button></form></div></aside>
@endauth
<main class="{{ auth()->check()?'main':'guest' }}">
@if(session('success'))<div hidden data-kardex-alert="success">{{ session('success') }}</div>@endif
@if($errors->any() && !request()->routeIs('login', 'password.edit'))<div hidden data-kardex-alert="error"><strong>Revisa los siguientes datos:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@yield('content')

</main>
@include('partials.photo-gallery')@livewireScripts

@if(config('mobile.enabled') && auth()->check())
<div id="device-status" role="status" aria-live="polite" hidden></div>
<script src="{{ asset('js/device-sync.js') }}?v={{ filemtime(public_path('js/device-sync.js')) }}" defer></script>
@endif
<script src="{{ asset('js/workspace-experience.js') }}?v={{ filemtime(public_path('js/workspace-experience.js')) }}" defer></script><link rel="stylesheet" href="{{ asset('css/workspace-experience.css') }}?v={{ filemtime(public_path('css/workspace-experience.css')) }}"></body></html>
