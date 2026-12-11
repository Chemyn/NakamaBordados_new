import type { Metadata } from 'next';
import ProductImage from '@/app/components/ProductImage';
import { productImageSrcset } from '@/lib/product-images';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { apiFetchAllProducts } from '@/lib/products-api';
import { jsonLdScript, priceRange, productHref } from '@/lib/product-seo';
import { pageMetadata, SITE_URL } from '@/lib/seo';
import {
  catalogCollections,
  findCollection,
  MAX_COLLECTION_CARDS,
  MIN_COLLECTION_PRODUCTS,
  summarizeCollection,
  type CatalogCollection,
  type CollectionSummary,
} from '../anime-collections';
import styles from '../page.module.css';

// Export estático: solo las colecciones con suficientes diseños.
export const dynamicParams = false;

type Params = { params: Promise<{ coleccion: string }> };

export async function generateStaticParams() {
  const catalog = await apiFetchAllProducts();
  return catalogCollections
    .filter(collection => summarizeCollection(collection, catalog).products.length >= MIN_COLLECTION_PRODUCTS)
    .map(collection => ({ coleccion: collection.slug }));
}

const formatMXN = (value: number) => `$${Math.round(value).toLocaleString('es-MX')}`;

function joinSpanish(items: string[]): string {
  if (items.length <= 1) return items.join('');
  return `${items.slice(0, -1).join(', ')} y ${items[items.length - 1]}`;
}

async function load(slug: string): Promise<{ collection: CatalogCollection; summary: CollectionSummary } | null> {
  const collection = findCollection(slug);
  if (!collection) return null;
  const summary = summarizeCollection(collection, await apiFetchAllProducts());
  return { collection, summary };
}

function describe({ collection, summary }: { collection: CatalogCollection; summary: CollectionSummary }): string {
  const garments = summary.garments.length ? joinSpanish(summary.garments.slice(0, 3)) : 'prendas';
  const price = summary.lowPrice ? ` desde ${formatMXN(summary.lowPrice)} MXN` : '';
  const who = collection.kind === 'anime' && summary.characters.length
    ? ` de ${joinSpanish(summary.characters.slice(0, 3))}`
    : '';
  return `${summary.products.length} diseños de ${collection.name}${who} en ${garments}${price}. Hechos en México por Nakama Bordados, con envíos a todo el país.`;
}

export async function generateMetadata({ params }: Params): Promise<Metadata> {
  const { coleccion } = await params;
  const data = await load(coleccion);
  if (!data) return {};
  const garments = data.summary.garments.slice(0, 2).join(' y ');
  const title = data.collection.kind === 'anime'
    ? `${data.collection.title}: ${garments || 'playeras y sudaderas'} | Nakama Bordados`
    : `${data.collection.title} en México | Nakama Bordados`;
  return pageMetadata({
    title,
    description: describe(data),
    path: `/ropa-anime/${data.collection.slug}/`,
    image: data.summary.products[0]?.images[0],
  });
}

export default async function CatalogCollectionPage({ params }: Params) {
  const { coleccion } = await params;
  const data = await load(coleccion);
  if (!data) notFound();
  const { collection, summary } = data;
  const url = `${SITE_URL}/ropa-anime/${collection.slug}/`;
  const topCharacters = summary.characters.slice(0, 12);
  const otherCollections = catalogCollections.filter(other => other.slug !== collection.slug);

  const faqs = [
    summary.garments.length > 0 && {
      q: `¿En qué prendas están los diseños de ${collection.name}?`,
      a: `Según el diseño, puedes elegirlo en ${joinSpanish(summary.garments)}. En cada ficha ves los estilos, colores y tallas disponibles.`,
    },
    summary.lowPrice > 0 && {
      q: `¿Cuánto cuesta una prenda de ${collection.name}?`,
      a: `Los precios empiezan en ${formatMXN(summary.lowPrice)} MXN y cambian según la prenda y el diseño. Consulta las promociones vigentes antes de pagar.`,
    },
    collection.kind === 'anime' && topCharacters.length > 0 && {
      q: `¿Qué personajes de ${collection.name} hay?`,
      a: `En el catálogo hay diseños de ${joinSpanish(topCharacters.slice(0, 8))}, entre otros.`,
    },
  ].filter((faq): faq is { q: string; a: string } => Boolean(faq));

  const jsonLd = {
    '@context': 'https://schema.org',
    '@graph': [
      {
        '@type': 'CollectionPage',
        '@id': `${url}#page`,
        name: collection.title,
        url,
        description: describe(data),
        inLanguage: 'es-MX',
        isPartOf: { '@id': `${SITE_URL}/#website` },
        mainEntity: {
          '@type': 'ItemList',
          numberOfItems: summary.products.length,
          itemListElement: summary.products.slice(0, 30).map((product, index) => ({
            '@type': 'ListItem',
            position: index + 1,
            url: `${SITE_URL}${productHref(product.id)}`,
            name: product.name,
          })),
        },
      },
      {
        '@type': 'BreadcrumbList',
        itemListElement: [
          { '@type': 'ListItem', position: 1, name: 'Inicio', item: `${SITE_URL}/` },
          { '@type': 'ListItem', position: 2, name: 'Ropa de anime', item: `${SITE_URL}/ropa-anime/` },
          { '@type': 'ListItem', position: 3, name: collection.name, item: url },
        ],
      },
    ],
  };

  return (
    <main lang="es-MX" className={styles.page}>
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: jsonLdScript(jsonLd) }} />
      <header className={styles.hero}>
        <div className="nk-container">
          <nav aria-label="Ruta de navegación" className={styles.breadcrumbs}>
            <Link href="/">Inicio</Link> / <Link href="/ropa-anime/">Ropa de anime</Link> / <span>{collection.name}</span>
          </nav>
          <h1>{collection.title}</h1>
          <p>{collection.intro}</p>
          <p>{describe(data)}</p>
          <Link className="nk-btn" href="#disenos">Ver los {summary.products.length} diseños</Link>
        </div>
      </header>

      <div className={`nk-container ${styles.content}`}>
        {collection.kind === 'anime' && topCharacters.length > 0 && (
          <section aria-labelledby="personajes">
            <h2 id="personajes">Personajes de {collection.name}</h2>
            <ul className={styles.chips}>
              {topCharacters.map(character => (
                <li key={character}>
                  <Link href={`/store/?tag=${encodeURIComponent(character)}`}>{character}</Link>
                </li>
              ))}
            </ul>
          </section>
        )}

        <section aria-labelledby="disenos">
          <h2 id="disenos">Diseños de {collection.name}</h2>
          <ul className={styles.productCards}>
            {summary.products.slice(0, MAX_COLLECTION_CARDS).map(product => (
              <li key={product.id}>
                <Link href={productHref(product.id)}>
                  {product.images[0] && <ProductImage src={product.images[0]} srcSet={productImageSrcset(product, product.images[0])} sizes="240px" alt={product.name} width={240} height={240} />}
                  <span>
                    {product.name}
                    <small className={styles.cardPrice}>Desde {formatMXN(priceRange(product).low)} MXN</small>
                  </span>
                </Link>
              </li>
            ))}
          </ul>
          {summary.products.length > MAX_COLLECTION_CARDS && (
            <p>
              <Link href={collection.storeHref}>Ver los {summary.products.length} diseños en la tienda</Link>
            </p>
          )}
        </section>

        {faqs.length > 0 && (
          <section aria-labelledby="preguntas">
            <h2 id="preguntas">Preguntas frecuentes</h2>
            {faqs.map(faq => (
              <div key={faq.q}>
                <h3>{faq.q}</h3>
                <p>{faq.a}</p>
              </div>
            ))}
            <p>
              Antes de pedir, revisa la <Link href="/guia-de-tallas/">guía de tallas</Link> y las{' '}
              <Link href="/faq/">preguntas sobre envíos</Link>.
            </p>
          </section>
        )}

        <nav className={styles.collectionLinks} aria-label="Más colecciones">
          {otherCollections.map(other => (
            <Link key={other.slug} href={`/ropa-anime/${other.slug}/`}>{other.title}</Link>
          ))}
          <Link href="/ropa-anime/">Toda la ropa de anime</Link>
        </nav>
      </div>
    </main>
  );
}
