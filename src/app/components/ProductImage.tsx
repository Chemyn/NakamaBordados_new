/* eslint-disable @next/next/no-img-element -- export estático: next/image con
   `unoptimized` no admite srcset propio, y los tamaños intermedios ya los
   genera WordPress (imageSrcsets del API de productos). */
import React from 'react';

type ProductImageProps = Omit<React.ImgHTMLAttributes<HTMLImageElement>, 'src' | 'srcSet' | 'width' | 'height'> & {
  src: string;
  /** srcset de WordPress (imageSrcsets[i]); sin él se usa solo src. */
  srcSet?: string;
  /** Ancho mostrado, p. ej. "(max-width: 768px) 240px, 300px". */
  sizes: string;
  width: number;
  height: number;
  /** Imagen principal (LCP): carga inmediata y prioridad alta. */
  priority?: boolean;
};

/**
 * Imagen de producto que descarga el tamaño adecuado (100–768 px) en lugar
 * del original de WordPress (1080 px o más, 100–800 KB).
 */
export default function ProductImage({
  src,
  srcSet,
  sizes,
  priority = false,
  loading,
  alt = '',
  style,
  ...rest
}: ProductImageProps) {
  return (
    <img
      {...rest}
      src={src}
      srcSet={srcSet || undefined}
      sizes={srcSet ? sizes : undefined}
      alt={alt}
      loading={priority ? 'eager' : loading ?? 'lazy'}
      fetchPriority={priority ? 'high' : undefined}
      decoding="async"
      style={{ color: 'transparent', ...style }}
    />
  );
}
