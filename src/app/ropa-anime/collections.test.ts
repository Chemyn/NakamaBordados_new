import { describe, expect, it } from 'vitest';
import type { Product, Variation } from '@/types/product';
import { clothingCollections, collectionMetadata, productsForCollection } from './collections';

const product = (name: string, variations: Variation[] = []): Product => ({
  id: name,
  name,
  sku: '',
  price: 300,
  description: '',
  categories: ['bordados'],
  tags: [],
  images: ['/diseno.jpg'],
  type: variations.length ? 'variable' : 'simple',
  variations,
  rating: 0,
  salesCount: 0,
});

const variant = (style: string): Variation => ({
  id: style,
  sku: style,
  price: 300,
  attributes: { Estilo: style },
  images: [`/${style}.jpg`],
  stock: null,
});

describe('colecciones de ropa de anime', () => {
  it('muestra la foto de la variante que coincide con cada colección', () => {
    const design = product('Diseño bordado', [variant('Hoodie'), variant('T-shirt')]);

    expect(productsForCollection([design], clothingCollections.playeras)[0]?.image).toBe('/T-shirt.jpg');
    expect(productsForCollection([design], clothingCollections.sudaderas)[0]?.image).toBe('/Hoodie.jpg');
  });

  it('usa el nombre para prendas sin atributo y respeta el estilo cuando existe', () => {
    const hoodie = product('Sudadera de la colección');
    const shirt = product('Playera bordada', [variant('Hoodie')]);

    expect(productsForCollection([hoodie, shirt], clothingCollections.playeras)).toEqual([]);
    expect(productsForCollection([hoodie, shirt], clothingCollections.sudaderas).map(({ name }) => name))
      .toEqual([hoodie.name, shirt.name]);
  });

  it('asigna a cada colección su propia dirección canónica', () => {
    expect(collectionMetadata(clothingCollections.playeras).alternates?.canonical).toBe('/ropa-anime/playeras/');
    expect(collectionMetadata(clothingCollections.sudaderas).alternates?.canonical).toBe('/ropa-anime/sudaderas/');
  });
});
