'use client';

import React, { useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { Product } from '@/types/product';
import { apiFetchProductBySlug, apiFetchProducts } from '@/lib/products-api';
import ProductClient from './ProductClient';
import { apiFetchDrops } from '@/lib/drops-api';

/**
 * Carga el producto EN RUNTIME (cliente) desde el API PHP/MySQL de WordPress.
 *
 * - /producto/<slug>/ (página estática): recibe `initialProduct` horneado en
 *   el build, así el HTML ya trae nombre, precio e imágenes para Google. Al
 *   abrirla se refrescan precio, stock, drop y relacionados sin mostrar el
 *   esqueleto de carga.
 * - /product/?id=<slug> (respaldo para productos aún sin página estática):
 *   el cascarón llega vacío y los datos se piden al abrir la página.
 */
/** Relacionados: por la categoría más específica del producto (best-effort). */
async function fetchRelated(product: Product): Promise<Product[]> {
  const categories = product.categories || [];
  if (categories.length === 0) return [];
  let cat = categories[categories.length - 1];
  if (categories.length > 1 && (cat === 'bordados' || cat === 'estampados')) {
    cat = categories[categories.length - 2];
  }
  const res = await apiFetchProducts({ category: cat, limit: 12 });
  return res.products.filter((rp) => rp.id !== product.id).slice(0, 4);
}

export default function ProductLoader({ slug, initialProduct }: { slug: string; initialProduct?: Product }) {
  const [product, setProduct] = useState<Product | null>(initialProduct ?? null);
  const [related, setRelated] = useState<Product[]>([]);
  const [status, setStatus] = useState<'loading' | 'ready' | 'notfound'>(initialProduct ? 'ready' : 'loading');
  const hasInitialProduct = Boolean(initialProduct);
  const initialProductRef = useRef(initialProduct);

  useEffect(() => {
    let active = true;
    const baked = initialProductRef.current;

    (async () => {
      if (!baked) setStatus('loading');

      // Con la ficha horneada ya se conocen id y categorías: drop y
      // relacionados se piden EN PARALELO con el refresco del producto
      // (antes iban en cadena: producto → drop → relacionados, ~3.5 s).
      const productPromise = apiFetchProductBySlug(slug);
      const bakedDrops = baked?.databaseId ? apiFetchDrops(baked.databaseId) : null;
      const bakedRelated = baked ? fetchRelated(baked) : null;
      bakedRelated?.then((items) => {
        if (active) setRelated(items);
      }).catch(() => undefined);

      const p = await productPromise;
      if (!active) return;

      if (!p) {
        // Con producto horneado, un fallo de red no debe ocultar la ficha.
        if (!baked) setStatus('notfound');
        return;
      }
      const dropResponse = bakedDrops && p.databaseId === baked?.databaseId
        ? await bakedDrops
        : p.databaseId ? await apiFetchDrops(p.databaseId) : await apiFetchDrops();
      if (!active) return;
      const drop = dropResponse.items.find((item) => item.productId === p.databaseId || item.productSlug === p.id);
      setProduct(drop ? { ...p, drop } : p);
      setStatus('ready');

      if (!bakedRelated) {
        const items = await fetchRelated(p);
        if (active) setRelated(items);
      }
    })();

    return () => {
      active = false;
    };
  }, [slug, hasInitialProduct]);

  if (status === 'loading') {
    return (
      <div className="nk-container pb-20" style={{ paddingTop: '100px', background: 'var(--nk-bg-body)', pointerEvents: 'none' }}>
        <div className="nk-detail-grid">
          {/* Columna Izquierda: Galería (Skeleton) */}
          <div style={{ display: 'flex', flexDirection: 'column', gap: '20px' }}>
            <div className="nk-skeleton nk-manga-border" style={{ aspectRatio: '1/1', width: '100%', boxShadow: 'var(--nk-manga-shadow-lg)' }}></div>
            {/* Miniaturas */}
            <div style={{ display: 'flex', gap: '15px' }}>
              <div className="nk-skeleton nk-manga-border" style={{ width: '80px', height: '80px', boxShadow: 'var(--nk-manga-shadow)' }}></div>
              <div className="nk-skeleton nk-manga-border" style={{ width: '80px', height: '80px', boxShadow: 'var(--nk-manga-shadow)' }}></div>
              <div className="nk-skeleton nk-manga-border" style={{ width: '80px', height: '80px', boxShadow: 'var(--nk-manga-shadow)' }}></div>
            </div>
          </div>

          {/* Columna Derecha: Detalles (Skeleton) */}
          <div style={{ display: 'flex', flexDirection: 'column', gap: '25px' }}>
            {/* Categoría / Badges */}
            <div className="nk-skeleton" style={{ width: '35%', height: '24px' }}></div>

            {/* Título del producto */}
            <div className="nk-skeleton" style={{ width: '90%', height: '48px' }}></div>

            {/* Precio */}
            <div className="nk-skeleton" style={{ width: '45%', height: '36px' }}></div>

            {/* Separador */}
            <div style={{ height: '2px', background: 'var(--nk-border)' }}></div>

            {/* Selección de Atributos */}
            <div style={{ display: 'flex', flexDirection: 'column', gap: '12px' }}>
              <div className="nk-skeleton" style={{ width: '25%', height: '18px' }}></div>
              <div style={{ display: 'flex', gap: '10px' }}>
                <div className="nk-skeleton" style={{ width: '60px', height: '42px' }}></div>
                <div className="nk-skeleton" style={{ width: '60px', height: '42px' }}></div>
                <div className="nk-skeleton" style={{ width: '60px', height: '42px' }}></div>
              </div>
            </div>

            {/* Fila de Cantidad y Botón Añadir */}
            <div style={{ display: 'flex', gap: '20px', alignItems: 'center', marginTop: '10px' }}>
              <div className="nk-skeleton nk-manga-border" style={{ width: '130px', height: '50px' }}></div>
              <div className="nk-skeleton nk-manga-border" style={{ flex: 1, height: '50px', boxShadow: 'var(--nk-manga-shadow)' }}></div>
            </div>

            {/* Confianza / Sellos */}
            <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '10px', marginTop: '10px' }}>
              <div className="nk-skeleton" style={{ height: '20px', width: '80%' }}></div>
              <div className="nk-skeleton" style={{ height: '20px', width: '80%' }}></div>
            </div>

            {/* Pestañas (Descripción / Cuidado) */}
            <div style={{ marginTop: '20px', display: 'flex', flexDirection: 'column', gap: '15px' }}>
              <div style={{ display: 'flex', gap: '15px' }}>
                <div className="nk-skeleton" style={{ width: '30%', height: '30px' }}></div>
                <div className="nk-skeleton" style={{ width: '30%', height: '30px' }}></div>
              </div>
              <div className="nk-skeleton nk-manga-border" style={{ width: '100%', height: '130px', boxShadow: 'var(--nk-manga-shadow)' }}></div>
            </div>
          </div>
        </div>
      </div>
    );
  }

  if (status === 'notfound' || !product) {
    return (
      <div
        style={{
          minHeight: '70vh',
          display: 'flex',
          flexDirection: 'column',
          alignItems: 'center',
          justifyContent: 'center',
          gap: '20px',
          textAlign: 'center',
          padding: '40px 20px',
        }}
      >
        <h1 style={{ fontFamily: 'Teko, sans-serif', fontSize: '3rem', margin: 0 }}>Producto no encontrado</h1>
        <p style={{ color: 'var(--nk-text-sec)', maxWidth: '480px' }}>
          Este producto no existe o ya no está disponible.
        </p>
        <Link href="/store" className="nk-btn" style={{ padding: '12px 28px' }}>
          Volver a la tienda
        </Link>
      </div>
    );
  }

  return (
    <>
      {/* En /producto/ la canónica la define la metadata de la página estática. */}
      {!hasInitialProduct && (
        <link rel="canonical" href={`https://nakamabordados.com/product/?id=${encodeURIComponent(product.id)}`} />
      )}
      <ProductClient initialProduct={product} relatedProducts={related} />
    </>
  );
}
