import React from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { Product } from '@/types/product';
import ProductClient from './ProductClient';

vi.mock('../context/CartContext', () => ({ useCart: () => ({ addToCart: vi.fn() }) }));
vi.mock('../context/CurrencyContext', () => ({
  useCurrency: () => ({ formatPrice: (value: number) => `$${value}`, currencyInfo: { currency: 'MXN' } }),
}));
vi.mock('../context/LanguageContext', () => ({ useLanguage: () => ({ t: (key: string) => key, language: 'es' }) }));
vi.mock('@/lib/analytics', () => ({ trackViewContent: vi.fn(), trackAddToCart: vi.fn() }));
vi.mock('../components/FreeShippingBadge', () => ({ default: () => <span>ENVIO GRATIS</span> }));
vi.mock('../components/ProductPrice', () => ({ default: () => <span>$300</span> }));

const base: Product = {
  id: 'levi-ackerman-look',
  databaseId: 10,
  name: 'Levi Ackerman Look',
  sku: 'ATL02',
  price: 360,
  description: '<p>Playera bordada.</p>',
  categories: ['attack-on-titan-bordados'],
  tags: ['Levi Ackerman'],
  images: ['https://nakamabordados.com/a.avif'],
  type: 'variable',
  variations: [{ id: 'v1', sku: 'X', price: 360, attributes: { Estilo: 'T-shirt', Size: 'M' }, stock: 5 }],
  rating: 5,
  salesCount: 3,
  reviews: [],
};

const giftCard: Product = {
  ...base,
  id: 'tarjeta-de-regalo-nakama',
  name: 'Tarjeta de regalo Nakama',
  categories: ['tarjetas-de-regalo'],
  tags: [],
  isGiftCard: true,
  variations: [300, 500].map(amount => ({ id: `gc-${amount}`, sku: 'GC', price: amount, attributes: { Monto: `$${amount}` }, stock: null })),
};

describe('ProductClient', () => {
  it('muestra tallas, promociones y envío en una prenda', () => {
    render(<ProductClient initialProduct={base} relatedProducts={[]} />);
    expect(screen.getByText('product.production_tab')).toBeTruthy();
    expect(screen.getByText('product.promos_title')).toBeTruthy();
    expect(screen.queryByText('Consulta tu saldo')).toBeNull();
  });

  it('adapta la ficha de la tarjeta de regalo: sin tallas, producción ni envío, con consulta de saldo', () => {
    render(<ProductClient initialProduct={giftCard} relatedProducts={[]} />);
    expect(screen.queryByText('product.production_tab')).toBeNull();
    expect(screen.queryByText('product.care_tab')).toBeNull();
    expect(screen.queryByText('product.sizes_tab')).toBeNull();
    expect(screen.queryByText('product.size_guide')).toBeNull();
    expect(screen.queryByText('product.promos_title')).toBeNull();
    expect(screen.queryByText('ENVIO GRATIS')).toBeNull();
    expect(screen.getByText('Cómo funciona')).toBeTruthy();
    expect(screen.getByText('Consulta tu saldo')).toBeTruthy();
    expect(screen.getByText('Entrega por correo')).toBeTruthy();
  });

  it('acepta fotos en el formulario de valoración', () => {
    render(<ProductClient initialProduct={base} relatedProducts={[]} />);
    fireEvent.click(screen.getByText('product.reviews_tab (0)'));
    const input = screen.getByLabelText('FOTOS (OPCIONAL)') as HTMLInputElement;
    expect(input.type).toBe('file');
    expect(input.multiple).toBe(true);
  });
});
