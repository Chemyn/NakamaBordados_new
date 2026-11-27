import { MetadataRoute } from 'next'

// Requerido para output: 'export' (genera /robots.txt estático en build).
export const dynamic = 'force-static'

const publicCatalogRules = {
  allow: '/',
  disallow: ['/admin/', '/api/', '/mi-cuenta/'],
}

export default function robots(): MetadataRoute.Robots {
  return {
    rules: [
      { userAgent: '*', ...publicCatalogRules },
      { userAgent: 'OAI-SearchBot', ...publicCatalogRules },
    ],
    sitemap: 'https://nakamabordados.com/sitemap.xml',
  }
}
