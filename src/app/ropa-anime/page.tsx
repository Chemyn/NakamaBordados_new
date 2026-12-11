import type { Metadata } from 'next';
import Link from 'next/link';
import { apiFetchAllProducts, apiFetchProducts } from '@/lib/products-api';
import { catalogCollections, MIN_COLLECTION_PRODUCTS, summarizeCollection } from './anime-collections';
import { clothingCollections } from './collections';
import styles from './page.module.css';
import { productHref } from '@/lib/product-seo';

const title = 'Ropa de anime bordada en México | Nakama Bordados';
const description = 'Explora playeras, sudaderas y gorras de anime en Nakama Bordados. Encuentra diseños bordados o estampados y cotiza tus propias prendas.';

export const metadata: Metadata = {
  title,
  description,
  alternates: { canonical: '/ropa-anime/' },
  openGraph: {
    title,
    description,
    url: '/ropa-anime/',
    siteName: 'Nakama Bordados',
    locale: 'es_MX',
    type: 'website',
    images: ['/og-banner.png'],
  },
  twitter: { card: 'summary_large_image', title, description, images: ['/og-banner.png'] },
};

export default async function AnimeClothingPage() {
  const { products } = await apiFetchProducts({ category: 'bordados', limit: 6, orderby: 'sales' });
  const catalog = await apiFetchAllProducts();
  const published = catalogCollections
    .map(collection => ({ collection, count: summarizeCollection(collection, catalog).products.length }))
    .filter(({ count }) => count >= MIN_COLLECTION_PRODUCTS);
  const byAnime = published.filter(({ collection }) => collection.kind === 'anime');
  const byType = published.filter(({ collection }) => collection.kind === 'category');

  return (
    <main lang="es-MX" className={styles.page}>
      <header className={styles.hero}>
        <div className="nk-container">
          <h1>Ropa de anime bordada en México</h1>
          <p>
            En Nakama Bordados encontrarás diseños inspirados en el anime, como los de One Piece y Naruto.
            Según el diseño, puedes elegir entre playeras, sudaderas con capucha (hoodies) y otros cortes.
            También tenemos gorras y prendas personalizadas.
          </p>
          <Link className="nk-btn" href="/store/?category=bordados">Ver ropa bordada</Link>
        </div>
      </header>

      <div className={`nk-container ${styles.content}`}>
        <section aria-labelledby="colecciones-anime">
          <h2 id="colecciones-anime">Encuentra tu prenda</h2>
          <div className={styles.collections}>
            {Object.values(clothingCollections).map(({ path, title, intro }) => (
              <article key={path}>
                <h3><Link href={path}>{title}</Link></h3>
                <p>{intro}</p>
              </article>
            ))}
            <article>
              <h3><Link href="/store/?category=estampados">Ropa de anime estampada</Link></h3>
              <p>Explora ilustraciones estampadas y <Link href="/store/?category=bordado-con-estampado">diseños que combinan bordado y estampado</Link> en la misma prenda.</p>
            </article>
            <article>
              <h3><Link href="/store/?category=gorras">Gorras</Link></h3>
              <p>Consulta los diseños de gorras disponibles en el catálogo de Nakama Bordados.</p>
            </article>
            <article>
              <h3><Link href="/cotizador/">Bordados personalizados</Link></h3>
              <p>Si tienes un diseño propio, usa el cotizador para configurar la prenda y solicitar tu cotización.</p>
            </article>
          </div>
        </section>

        {byAnime.length > 0 && (
          <section aria-labelledby="por-anime">
            <h2 id="por-anime">Ropa por anime</h2>
            <ul className={styles.chips}>
              {byAnime.map(({ collection, count }) => (
                <li key={collection.slug}>
                  <Link href={`/ropa-anime/${collection.slug}/`}>{collection.name} ({count})</Link>
                </li>
              ))}
            </ul>
            {byType.length > 0 && (
              <p>
                También puedes ver{' '}
                {byType.map(({ collection }, index) => (
                  <span key={collection.slug}>
                    {index > 0 && (index === byType.length - 1 ? ' y ' : ', ')}
                    <Link href={`/ropa-anime/${collection.slug}/`}>{collection.title.toLowerCase()}</Link>
                  </span>
                ))}
                .
              </p>
            )}
          </section>
        )}

        {products.length > 0 && (
          <section aria-labelledby="disenos-bordados">
            <h2 id="disenos-bordados">Diseños bordados del catálogo</h2>
            <ul className={styles.products}>
              {products.map((product) => (
                <li key={product.id}>
                  <Link href={productHref(product.id)}>{product.name}</Link>
                </li>
              ))}
            </ul>
          </section>
        )}

        <section aria-labelledby="antes-de-comprar">
          <h2 id="antes-de-comprar">Antes de hacer tu pedido</h2>
          <p>Consulta la <Link href="/guia-de-tallas/">guía de tallas</Link> y revisa las <Link href="/faq/">preguntas frecuentes sobre pedidos y envíos</Link>.</p>
        </section>
      </div>
    </main>
  );
}
