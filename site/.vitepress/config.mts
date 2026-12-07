import { defineConfig, type HeadConfig } from 'vitepress'
import { withMermaid } from 'vitepress-plugin-mermaid'

const repoEditBase = 'https://github.com/mdahamshi/stratum/edit/main/site'

const docsOrigin = 'https://docs.storvanta.app'

export default withMermaid(
  defineConfig({
    lang: 'en-US',
    title: 'Storvanta',
    description: 'Intelligent, storage-aware backups for Docker and Proxmox VM/LXC disks. See what can be safely excluded, reduce backup overhead, and verify that your recovery process works.',
    sitemap: { hostname: 'https://storvanta.app' },
    appearance: 'dark',
    head: [
      ['link', { rel: 'icon', type: 'image/svg+xml', href: '/favicon.svg' }],
      ['link', { rel: 'apple-touch-icon', href: '/apple-touch-icon.png' }],
      ['link', { rel: 'icon', type: 'image/x-icon', href: '/favicon.ico', sizes: 'any' }],
      ['link', { rel: 'stylesheet', href: 'https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700' }],
      // og-light.png stays an unwired spare (docs/storvanta-website-copy.md, Docs-site social card): an OG card sends one image, so only the dark default is wired.
      ['meta', { property: 'og:type', content: 'website' }],
      ['meta', { property: 'og:image', content: `${docsOrigin}/og/og-default.png` }],
      ['meta', { property: 'og:image:width', content: '1200' }],
      ['meta', { property: 'og:image:height', content: '630' }],
      ['meta', { property: 'og:image:alt', content: 'Storvanta — verified recovery, not a smaller backup.' }],
      ['meta', { name: 'twitter:card', content: 'summary_large_image' }],
      ['meta', { name: 'twitter:image', content: `${docsOrigin}/og/og-default.png` }],
      ['meta', { property: 'og:site_name', content: 'Storvanta' }]
    ],
    transformPageData(pageData, { siteConfig }) {
      const relativePath = pageData.relativePath
      const ogUrl =
        relativePath === 'index.md'
          ? docsOrigin + '/'
          : docsOrigin + '/' + relativePath.replace(/\.md$/, '.html')
      const ogTitle = pageData.title || siteConfig.site.title
      const ogDescription =
        pageData.frontmatter?.description ||
        pageData.description ||
        siteConfig.site.description

      const head: HeadConfig[] = [
        ['meta', { property: 'og:url', content: ogUrl }],
        ['link', { rel: 'canonical', href: ogUrl }],
        ['meta', { property: 'og:title', content: ogTitle }],
        ['meta', { property: 'og:description', content: ogDescription }]
      ]

      if (relativePath === 'index.md') {
        head.push([
          'script',
          { type: 'application/ld+json' },
          JSON.stringify({
            '@context': 'https://schema.org',
            '@type': 'SoftwareApplication',
            name: 'Storvanta',
            url: 'https://storvanta.app/',
            description: siteConfig.site.description,
            applicationCategory: 'UtilitiesApplication',
            operatingSystem: 'Self-hosted (Docker)'
          })
        ])
      }

      pageData.frontmatter = pageData.frontmatter || {}
      pageData.frontmatter.head = [...(pageData.frontmatter.head || []), ...head]

      return pageData
    },
    themeConfig: {
      logo: '/logo.svg',
      socialLink: { icon: 'github', link: 'https://github.com/mdahamshi/stratum' },
      nav: [
        { text: 'Home', link: '/' },
        { text: 'Docs', link: '/start/what-is-storvanta' },
        { text: 'Recovery Score', link: '/trust/recovery-score' }
      ],
      sidebar: [
        {
          text: 'Start Here',
          items: [
            { text: 'What Storvanta is', link: '/start/what-is-storvanta' },
            { text: 'Prerequisites', link: '/start/prerequisites' },
            { text: 'Install', link: '/start/install' },
            { text: 'Quick start', link: '/start/quick-start' }
          ]
        },
        {
          text: 'Using Storvanta',
          items: [
            { text: 'SSH keys', link: '/using/ssh-keys' },
            { text: 'Servers & discovery', link: '/using/servers-and-discovery' },
            { text: 'Classification review', link: '/using/classification-review' },
            { text: 'What gets backed up', link: '/using/what-gets-backed-up' },
            { text: 'Plans & finalization', link: '/using/plans-and-finalization' },
            {
              text: 'Storage accounts, destinations & repositories',
              link: '/using/storage-and-repositories'
            },
            { text: 'Schedules & retention', link: '/using/schedules-and-retention' },
            {
              text: 'Restore',
              collapsed: false,
              items: [
                { text: 'Overview', link: '/using/restore' },
                { text: 'File browser & selective restore', link: '/using/restore-file-browser' }
              ]
            },
            { text: 'Migration helper', link: '/using/migration-helper' },
            { text: 'Alerts', link: '/using/alerts' },
            { text: 'Interface', link: '/using/interface' }
          ]
        },
        {
          text: 'Concepts',
          items: [
            { text: 'data_nature vs tier', link: '/concepts/data-nature-vs-tier' },
            { text: 'Rule resolution order', link: '/concepts/rule-resolution-order' },
            { text: 'The policy matrix', link: '/concepts/policy-matrix' },
            { text: 'Why UNKNOWN blocks finalization', link: '/concepts/why-unknown-blocks-finalization' },
            { text: 'Shared mounts', link: '/concepts/shared-mounts' },
            { text: 'NOT_BACKABLE', link: '/concepts/not-backable' }
          ]
        },
        {
          text: 'Trust & Recovery',
          items: [
            { text: 'Integrity vs verified restore', link: '/trust/integrity-vs-verified-restore' },
            { text: 'The Recovery Score', link: '/trust/recovery-score' },
            { text: 'The staleness cap', link: '/trust/staleness-cap' },
            { text: 'The unknown-data penalty', link: '/trust/unknown-data-penalty' },
            { text: 'Restore-safety (Proxmox VM vs LXC)', link: '/trust/restore-safety' }
          ]
        },
        {
          text: 'Advanced Guides',
          items: [
            { text: 'Docker sizing (bind vs named volume)', link: '/advanced/docker' },
            { text: 'Proxmox Disk Layout Advisor', link: '/advanced/proxmox-disk-layout-advisor' },
            { text: 'Storage policies (.backup-policy, docker label)', link: '/advanced/storage-policies' },
            { text: 'Coolify / Dokploy notes', link: '/advanced/coolify-dokploy' }
          ]
        },
        {
          text: 'Reference',
          items: [
            { text: 'Config keys & env vars', link: '/reference/config-and-env' },
            { text: 'Enums', link: '/reference/enums' },
            { text: 'Curated rules', link: '/reference/curated-rules' },
            { text: 'Audit log', link: '/reference/audit-log' },
            { text: 'Queues & supervisors', link: '/reference/queues-and-supervisors' }
          ]
        },
        {
          text: 'Contributing / Architecture',
          items: [
            { text: 'Models & relations', link: '/architecture/models-and-relations' },
            { text: 'The ServerExecutor seam', link: '/architecture/server-executor' },
            { text: 'Job / queue topology', link: '/architecture/job-queue-topology' },
            { text: 'Architecture decision records (ADRs)', link: '/architecture/adrs' },
            { text: 'Build-order task log & agent workflow', link: '/architecture/build-order-and-workflow' },
            { text: 'Running the quality gates', link: '/architecture/quality-gates' }
          ]
        },
        {
          text: 'Known limitations (v0.1)',
          link: '/known-limitations'
        }
      ],
      search: {
        provider: 'local'
      },
      editLink: {
        pattern: `${repoEditBase}/:path`,
        text: 'Edit this page on GitHub'
      }
    }
  })
)