<!DOCTYPE html>
<html lang="tr" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>TSI — TürkçeSesİndir.com</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=poppins:400,500,600,700&display=swap" rel="stylesheet" />
    <script>window.__INITIAL_AUTH__ = @json(['user' => auth()->user()]);</script>
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.jsx'])
</head>
<body class="bg-[#0e1518] text-[#f9f8ff] antialiased selection:bg-[#f5c518] selection:text-[#0e1518]">
    <div id="root"></div>
</body>
</html>
