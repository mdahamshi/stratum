import { defineConfig } from 'vitepress'
import { withMermaid } from 'vitepress-plugin-mermaid'

const repoEditBase = 'https://git.l/mdahamshi/stratum/edit/main/site'

export default withMermaid(
  defineConfig({
    lang: 'en-US',
    title: 'Stratum',
    description: 'Storage-aware backup and recovery documentation',
    appearance: 'dark',
    themeConfig: {
      nav: [
        { text: 'Home', link: '/' },
        { text: 'Guide', link: '/guide' }
      ],
      sidebar: [
        {
          text: 'Guide',
          items: [{ text: 'Getting Started', link: '/guide' }]
        }
      ],
      search: {
        provider: 'local'
      },
      editLink: {
        pattern: `${repoEditBase}/:path`,
        text: 'Edit this page on Gitea'
      }
    }
  })
)