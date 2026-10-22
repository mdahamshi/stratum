<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <?php $tagline = 'Back up what matters. ' . 'Recover with confidence.'; $title = 'Storvanta — ' . $tagline; ?>
    @include('partials.head')
</head>

<body class="font-sans antialiased bg-[#F4F7FB] text-[#1E293B] dark:bg-[#14243A] dark:text-[#F4F7FB] min-h-screen flex flex-col">
    <header class="flex items-center justify-between px-6 py-4 border-b border-[#DCE4EE] dark:border-[#3E3E3A] bg-white dark:bg-[#14243A]">
        <x-app-logo-icon class="w-10 h-10 text-[#14243A] dark:text-[#51A4FB]" />
    </header>

    <main class="flex-1 flex items-center justify-center px-6 py-16">
        <div class="w-full max-w-3xl text-center">
            <h1 class="text-4xl md:text-5xl lg:text-6xl font-bold tracking-tight text-[#14243A] dark:text-white mb-6">
                Back up what matters. Recover with confidence.
            </h1>

            <p class="text-lg md:text-xl text-[#64748B] dark:text-[#A1A09A] mb-10 max-w-2xl mx-auto leading-relaxed">
                Understand your storage, identify data that can be rebuilt, and create leaner backups with recovery verification built in.
            </p>

            <div class="flex flex-col sm:flex-row items-center justify-center gap-4 mb-16">
                <a href="{{ route('login') }}"
                    class="inline-flex items-center justify-center px-8 py-3 text-base font-medium text-white bg-[#2563EB] hover:bg-[#1D4ED8] rounded-lg transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-[#2563EB] focus:ring-offset-2 dark:focus:ring-offset-[#14243A]">
                    Sign in
                </a>
                <a href="{{ route('register') }}"
                    class="inline-flex items-center justify-center px-8 py-3 text-base font-medium text-[#2563EB] hover:bg-[#2563EB]/10 rounded-lg transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-[#2563EB] focus:ring-offset-2 dark:focus:ring-offset-[#14243A] dark:text-[#51A4FB] dark:hover:bg-[#51A4FB]/10">
                    Create account
                </a>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-8 text-left">
                <article class="p-6 bg-white dark:bg-[#161615] rounded-xl border border-[#DCE4EE] dark:border-[#3E3E3A] shadow-sm">
                    <h2 class="text-xl font-semibold text-[#14243A] dark:text-white mb-3">Storage intelligence</h2>
                    <p class="text-[#64748B] dark:text-[#A1A09A] leading-relaxed">
                        Understand what needs protection. Classify storage data and make backup decisions easier to inspect.
                    </p>
                </article>

                <article class="p-6 bg-white dark:bg-[#161615] rounded-xl border border-[#DCE4EE] dark:border-[#3E3E3A] shadow-sm">
                    <h2 class="text-xl font-semibold text-[#14243A] dark:text-white mb-3">Lean backups</h2>
                    <p class="text-[#64748B] dark:text-[#A1A09A] leading-relaxed">
                        See what can be safely excluded to reduce backup size and overhead.
                    </p>
                </article>

                <article class="p-6 bg-white dark:bg-[#161615] rounded-xl border border-[#DCE4EE] dark:border-[#3E3E3A] shadow-sm relative">
                    <h2 class="text-xl font-semibold text-[#14243A] dark:text-white mb-3 flex items-center gap-2">
                        Verified recovery
                        <span class="inline-flex items-center justify-center w-5 h-5 rounded-full bg-[#36C7B7] text-white text-xs font-medium">✓</span>
                    </h2>
                    <p class="text-[#64748B] dark:text-[#A1A09A] leading-relaxed">
                        Test whether your recovery process works—not just whether a backup job completed.
                    </p>
                </article>
            </div>
        </div>
    </main>

    <footer class="px-6 py-8 border-t border-[#DCE4EE] dark:border-[#3E3E3A] bg-white dark:bg-[#14243A]">
        <p class="text-sm text-[#64748B] dark:text-[#A1A09A] text-center">
            Storvanta — Storage-aware backup & verified recovery for Docker and Proxmox.
        </p>
    </footer>
</body>

</html>