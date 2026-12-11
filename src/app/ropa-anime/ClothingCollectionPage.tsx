import Image from 'next/image';
import Link from 'next/link';
import { apiFetchProducts } from '@/lib/products-api';
import { clothingCollections, productsForCollection, type ClothingCollection } from './collections';
import styles from './page.module.css';
import { productHref } from '@/lib/product-seo';

export default async function ClothingCollectionPage({ collection }: { collection: ClothingCollection }) {
  const { products } = await apiFetchProducts({ category: 'bordados', limit: 24, orderby: 'sales' });
  const designs = productsForCollection(products, collection);

  return (
    <main lang="es-MX" className={styles.page}>
      <header className={styles.hero}>
        <div className="nk-container">
          <h1>{collection.title}</h1>
          <p>{collection.intro}</p>
          <Link className="nk-btn" href={designs.length ? '#disenos' : '/store/?category=bordados'}>
            {designs.length ? 'Ver diseños' : 'Ver el catálogo de bordados'}
          </Link>
        </div>
      </header>

      <div className={`nk-container ${styles.content}`}>
        {designs.length > 0 && (
          <section aria-labelledby="disenos">
            <h2 id="disenos">Diseños del catálogo</h2>
            <ul className={styles.productCards}>
              {designs.map((design) => (
                <li key={design.id}>
                  <Link href={productHref(design.id)}>
                    {design.image && <Image src={design.image} alt="" width={240} height={240} />}
                    <span>{design.name}</span>
                  </Link>
                </li>
              ))}
            </ul>
          </section>
        )}

        <section aria-labelledby="tallas">
          <h2 id="tallas">Cómo elegir el corte y la talla</h2>
          <p>{collection.fit}</p>
          <Link href="/guia-de-tallas/">Consultar la guía de tallas</Link>
        </section>

        <nav className={styles.collectionLinks} aria-label="Más ropa de anime">
          {Object.values(clothingCollections).filter(({ path }) => path !== collection.path).map(({ path, title }) => (
            <Link key={path} href={path}>{title}</Link>
          ))}
          <Link href="/ropa-anime/">Toda la ropa de anime</Link>
        </nav>
      </div>
    </main>
  );
}
