import { MetadataRoute } from 'next'
import { apiFetchAllProducts, apiFetchProductSlugs } from '@/lib/products-api'
import { catalogCollections, MIN_COLLECTION_PRODUCTS, summarizeCollection } from './ropa-anime/anime-collections'
import { clothingCollections } from './ropa-anime/collections'
import { productHref } from '@/lib/product-seo'

// Requerido para output: 'export'. Sin new Date() → salida determinista
// (el FTP incremental no lo re-sube en cada build si no cambió el catálogo).
export const dynamic = 'force-static'

export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  const baseUrl = 'https://nakamabordados.com'

  // Slugs desde el API PHP/MySQL rápido (no GraphQL).
  let slugs: string[] = []
  try {
    slugs = await apiFetchProductSlugs()
  } catch (error) {
    console.error('Error fetching product slugs for sitemap:', error)
  }

  const productUrls = slugs.map((slug) => ({
    url: `${baseUrl}${productHref(slug)}`,
    changeFrequency: 'weekly' as const,
    priority: 0.7,
  }))

  const staticUrls = [
    { url: `${baseUrl}/`, changeFrequency: 'daily' as const, priority: 1 },
    { url: `${baseUrl}/store/`, changeFrequency: 'daily' as const, priority: 0.8 },
    { url: `${baseUrl}/ropa-anime/`, changeFrequency: 'weekly' as const, priority: 0.8 },
    { url: `${baseUrl}/drops/`, changeFrequency: 'daily' as const, priority: 0.9 },
    { url: `${baseUrl}/cotizador/`, changeFrequency: 'monthly' as const, priority: 0.8 },
    { url: `${baseUrl}/promociones/`, changeFrequency: 'weekly' as const, priority: 0.6 },
    { url: `${baseUrl}/guia-de-tallas/`, changeFrequency: 'monthly' as const, priority: 0.5 },
    { url: `${baseUrl}/faq/`, changeFrequency: 'monthly' as const, priority: 0.5 },
  ]

  const collectionUrls = Object.values(clothingCollections).map(({ path }) => ({ url: `${baseUrl}${path}` }))

  // Colecciones por anime y por tipo (mismo filtro que generateStaticParams).
  const catalog = await apiFetchAllProducts()
  const catalogCollectionUrls = catalogCollections
    .filter((collection) => summarizeCollection(collection, catalog).products.length >= MIN_COLLECTION_PRODUCTS)
    .map(({ slug }) => ({ url: `${baseUrl}/ropa-anime/${slug}/`, changeFrequency: 'weekly' as const, priority: 0.8 }))

  return [...staticUrls, ...collectionUrls, ...catalogCollectionUrls, ...productUrls]
}
