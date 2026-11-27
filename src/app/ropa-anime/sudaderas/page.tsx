import ClothingCollectionPage from '../ClothingCollectionPage';
import { clothingCollections, collectionMetadata } from '../collections';

const collection = clothingCollections.sudaderas;
export const metadata = collectionMetadata(collection);

export default function AnimeHoodiesPage() {
  return <ClothingCollectionPage collection={collection} />;
}
