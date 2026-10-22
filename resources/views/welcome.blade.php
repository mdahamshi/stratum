<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <?php $tagline = 'Back up what matters. ' . 'Recover with confidence.'; $title = 'Storvanta — ' . $tagline; ?>
    @include('partials.head')
</head>

<body class="font-sans antialiased bg-cloud-gray text-slate dark:bg-midnight-navy dark:text-cloud-gray min-h-screen flex flex-col">
    <header class="flex items-center justify-between px-6 py-4 border-b border-mist dark:border-zinc-800 bg-white dark:bg-midnight-navy">
        <x-app-logo-icon class="w-10 h-10 text-midnight-navy dark:text-sky-blue" />
    </header>

    <main class="flex-1 flex items-center justify-center px-6 py-16">
        <div class="w-full max-w-3xl text-center">
            <h1 class="text-4xl md:text-5xl lg:text-6xl font-bold tracking-tight text-midnight-navy dark:text-white mb-6">
                Back up what matters. Recover with confidence.
            </h1>

            <p class="text-lg md:text-xl text-muted-slate dark:text-zinc-400 mb-10 max-w-2xl mx-auto leading-relaxed">
                Understand your storage, identify data that can be rebuilt, and create leaner backups with recovery verification built in.
            </p>

            <div class="flex flex-col sm:flex-row items-center justify-center gap-4 mb-16">
                <a href="{{ route('login') }}"
                    class="inline-flex items-center justify-center px-8 py-3 text-base font-medium text-white bg-access-blue hover:bg-access-blue/85 rounded-lg transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-access-blue focus:ring-offset-2 dark:focus:ring-offset-midnight-navy">
                    Sign in
                </a>
                <a href="{{ route('register') }}"
                    class="inline-flex items-center justify-center px-8 py-3 text-base font-medium text-access-blue hover:bg-access-blue/10 rounded-lg transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-access-blue focus:ring-offset-2 dark:focus:ring-offset-midnight-navy dark:text-sky-blue dark:hover:bg-sky-blue/10">
                    Create account
                </a>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-8 text-left">
                <article class="p-6 bg-white dark:bg-zinc-950 rounded-xl border border-mist dark:border-zinc-800 shadow-sm">
                    <h2 class="text-xl font-semibold text-midnight-navy dark:text-white mb-3">Storage intelligence</h2>
                    <p class="text-muted-slate dark:text-zinc-400 leading-relaxed">
                        Understand what needs protection. Classify storage data and make backup decisions easier to inspect.
                    </p>
                </article>

                <article class="p-6 bg-white dark:bg-zinc-950 rounded-xl border border-mist dark:border-zinc-800 shadow-sm">
                    <h2 class="text-xl font-semibold text-midnight-navy dark:text-white mb-3">Lean backups</h2>
                    <p class="text-muted-slate dark:text-zinc-400 leading-relaxed">
                        See what can be safely excluded to reduce backup size and overhead.
                    </p>
                </article>

                <article class="p-6 bg-white dark:bg-zinc-950 rounded-xl border border-mist dark:border-zinc-800 shadow-sm relative">
                    <h2 class="text-xl font-semibold text-midnight-navy dark:text-white mb-3 flex items-center gap-2">
                        Verified recovery
                        <span class="inline-flex items-center justify-center w-5 h-5 rounded-full bg-recovery-teal text-white text-xs font-medium">✓</span>
                    </h2>
                    <p class="text-muted-slate dark:text-zinc-400 leading-relaxed">
                        Test whether your recovery process works—not just whether a backup job completed.
                    </p>
                </article>
            </div>
        </div>
    </main>

    <footer class="px-6 py-8 border-t border-mist dark:border-zinc-800 bg-white dark:bg-midnight-navy">
        <p class="text-sm text-muted-slate dark:text-zinc-400 text-center">
            Storvanta — Storage-aware backup & verified recovery for Docker and Proxmox.
        </p>
    </footer>
</body>

</html>