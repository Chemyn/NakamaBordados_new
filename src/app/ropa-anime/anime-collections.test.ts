import { describe, expect, it } from 'vitest';
import type { Product } from '@/types/product';
import { catalogCollections, findCollection, summarizeCollection } from './anime-collections';

const product = (id: string, categories: string[], tags: string[], salesCount: number, estilo = 'T-shirt', price = 300): Product => ({
  id,
  name: id,
  sku: id,
  price,
  description: '',
  categories,
  tags,
  images: [],
  type: 'variable',
  variations: [{ id: `${id}-v`, sku: id, price, attributes: { Estilo: estilo }, stock: null }],
  rating: 5,
  salesCount,
});

const catalog = [
  product('gojo-1', ['jujutsu-kaisen-bordados', 'bordados'], ['Satoru Gojo'], 5),
  product('gojo-2', ['jujutsu-kaisen-estampado'], ['Satoru Gojo'], 50, 'Sudadera', 520),
  product('sukuna', ['jujutsu-kaisen-bordados'], ['Ryomen Sukuna', 'BORDADO'], 10),
  product('luffy', ['one-piece-bordados'], ['Monkey D. Luffy'], 99),
  product('gorra-ace', ['gorras'], ['Ace'], 3, '', 280),
];

describe('anime-collections', () => {
  it('reúne los productos de un anime por categoría, más vendidos primero', () => {
    const summary = summarizeCollection(findCollection('jujutsu-kaisen')!, catalog);
    expect(summary.products.map(p => p.id)).toEqual(['gojo-2', 'sukuna', 'gojo-1']);
    expect(summary.characters).toEqual(['Satoru Gojo', 'Ryomen Sukuna']);
    expect(summary.garments).toEqual(['playera', 'sudadera']);
    expect(summary.lowPrice).toBe(300);
  });

  it('separa las colecciones por técnica y tipo de prenda', () => {
    expect(summarizeCollection(findCollection('ropa-estampada')!, catalog).products.map(p => p.id)).toEqual(['gojo-2']);
    expect(summarizeCollection(findCollection('ropa-bordada')!, catalog).products).toHaveLength(3);
    expect(summarizeCollection(findCollection('gorras')!, catalog).products.map(p => p.id)).toEqual(['gorra-ace']);
  });

  it('usa slugs únicos y aptos para URL', () => {
    const slugs = catalogCollections.map(c => c.slug);
    expect(new Set(slugs).size).toBe(slugs.length);
    slugs.forEach(slug => expect(slug).toMatch(/^[a-z0-9-]+$/));
    expect(slugs).not.toContain('playeras');
    expect(slugs).not.toContain('sudaderas');
  });
});
