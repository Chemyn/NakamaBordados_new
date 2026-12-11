import { describe, expect, it } from 'vitest';
import type { Product, Variation } from '@/types/product';
import {
  animeForProduct,
  buildProductDescription,
  buildProductJsonLd,
  buildProductTitle,
  garmentsForProduct,
  isStaticProductSlug,
  jsonLdScript,
  productHref,
  productPath,
  techniqueForProduct,
} from './product-seo';

const variation = (estilo: string, price: number, stock: number | null = 10): Variation => ({
  id: `${estilo}-${price}`,
  sku: 'X',
  price,
  attributes: { Estilo: estilo, Color: 'Negro', Size: 'M' },
  stock,
});

const product = (overrides: Partial<Product> = {}): Product => ({
  id: 'levi-ackerman-look',
  name: 'Levi Ackerman Look',
  sku: 'ATL02',
  price: 360,
  description: '',
  categories: ['attack-on-titan-bordados', 'fb', 'bordados'],
  tags: ['Levi Ackerman'],
  images: ['https://nakamabordados.com/a.avif'],
  type: 'variable',
  variations: [variation('T-shirt', 360), variation('Oversize', 420), variation('Sudadera', 560), variation('Hoodie', 660)],
  rating: 5,
  salesCount: 36,
  ...overrides,
});

describe('product-seo', () => {
  it('genera rutas estáticas solo para slugs simples', () => {
    expect(productPath('levi-ackerman-look')).toBe('/producto/levi-ackerman-look/');
    expect(isStaticProductSlug('levi-ackerman-look')).toBe(true);
    expect(isStaticProductSlug('oversize-premium-240g-m%c2%b2')).toBe(false);
    expect(productHref('levi-ackerman-look')).toBe('/producto/levi-ackerman-look/');
    expect(productHref('oversize-premium-240g-m%c2%b2')).toBe('/product/?id=oversize-premium-240g-m%C2%B2');
  });

  it('deduce anime, prendas y técnica de los datos de WooCommerce', () => {
    const p = product();
    expect(animeForProduct(p)).toBe('Attack on Titan');
    expect(garmentsForProduct(p)).toEqual(['playera', 'sudadera', 'hoodie']);
    expect(techniqueForProduct(p)).toBe('bordado');
    expect(techniqueForProduct(product({ categories: ['bordado-con-estampado'] }))).toBe('bordado y estampado');
    expect(animeForProduct(product({ categories: ['bordado-con-estampado'] }))).toBeNull();
  });

  it('arma un título con anime y prenda sin pasar de 65 caracteres', () => {
    const title = buildProductTitle(product());
    expect(title).toContain('Levi Ackerman Look de Attack on Titan');
    expect(title).toBe('Levi Ackerman Look de Attack on Titan: playera bordada');
    expect(title.length).toBeLessThanOrEqual(65);
    expect(buildProductTitle(product({ name: 'Gojo', categories: ['jujutsu-kaisen-bordados'], variations: [variation('T-shirt', 1), variation('Hoodie', 2)] })))
      .toBe('Gojo de Jujutsu Kaisen: playera y hoodie bordados');
  });

  it('no repite el anime si ya está en el nombre', () => {
    const title = buildProductTitle(product({ name: 'Naruto Uzumaki', categories: ['naruto-estampado'], variations: [variation('T-shirt', 300)] }));
    expect(title).toBe('Naruto Uzumaki: playera estampada | Nakama Bordados');
  });

  it('crea descripciones únicas con personaje y precio', () => {
    const description = buildProductDescription(product());
    expect(description).toContain('Levi Ackerman Look (Attack on Titan)');
    expect(description).toContain('desde $360 MXN');
    expect(description).toContain('Playera, sudadera y hoodie con diseño bordado');
  });

  it('incluye el personaje cuando no hay anime ni aparece en el nombre', () => {
    expect(buildProductDescription(product({ name: 'Centipede', categories: ['bordado-con-estampado'], tags: ['Ken Kaneki'] })))
      .toContain('Centipede (Ken Kaneki)');
  });

  it('genera Product con AggregateOffer y sin calificación si no hay reseñas', () => {
    const data = buildProductJsonLd(product()) as { '@graph': Array<Record<string, unknown>> };
    const node = data['@graph'][0];
    expect(node['@type']).toBe('Product');
    expect(node.offers).toMatchObject({ '@type': 'AggregateOffer', lowPrice: '360.00', highPrice: '660.00', offerCount: 4, priceCurrency: 'MXN', availability: 'https://schema.org/InStock' });
    expect(node.aggregateRating).toBeUndefined();
    expect(data['@graph'][1]['@type']).toBe('BreadcrumbList');
  });

  it('usa título y descripción propios para la tarjeta de regalo', () => {
    const gift = product({
      id: 'tarjeta-de-regalo-nakama',
      name: 'Tarjeta de regalo Nakama',
      categories: ['tarjetas-de-regalo'],
      tags: [],
      isGiftCard: true,
      variations: [300, 500, 1000, 2000].map(amount => ({ ...variation('', amount), attributes: { Monto: `$${amount}` } })),
    });
    expect(buildProductTitle(gift)).toBe('Tarjeta de regalo de ropa de anime: $300 a $2,000 MXN');
    expect(buildProductDescription(gift)).toBe(
      'Regala ropa de anime bordada sin adivinar la talla: tarjeta de regalo Nakama de $300 a $2,000 MXN. Llega por correo, se canjea en la página de pago y el saldo no vence.',
    );
  });

  it('incluye la colección del anime en la ruta de navegación cuando existe', () => {
    const data = buildProductJsonLd(product(), { name: 'Attack on Titan', path: '/ropa-anime/attack-on-titan/' }) as {
      '@graph': Array<{ itemListElement?: Array<{ name: string; item: string }> }>;
    };
    expect(data['@graph'][1].itemListElement?.map(crumb => crumb.name)).toEqual(['Inicio', 'Ropa de anime', 'Attack on Titan', 'Levi Ackerman Look']);
    expect(data['@graph'][1].itemListElement?.[2].item).toBe('https://nakamabordados.com/ropa-anime/attack-on-titan/');
  });

  it('agrega la calificación promedio cuando hay reseñas', () => {
    const data = buildProductJsonLd(product({
      reviews: [
        { id: '1', name: 'A', rating: 5, comment: 'Excelente', date: '' },
        { id: '2', name: 'B', rating: 4, comment: 'Bien', date: '' },
      ],
    })) as { '@graph': Array<Record<string, unknown>> };
    expect(data['@graph'][0].aggregateRating).toMatchObject({ ratingValue: '4.5', reviewCount: 2 });
  });

  it('marca agotado o preventa según stock y drop', () => {
    const out = buildProductJsonLd(product({ variations: [variation('T-shirt', 300, 0)] })) as { '@graph': Array<{ offers?: { availability: string } }> };
    expect(out['@graph'][0].offers?.availability).toBe('https://schema.org/OutOfStock');
  });

  it('escapa < al serializar el JSON-LD', () => {
    expect(jsonLdScript({ a: '</script>' })).not.toContain('</script>');
  });
});
