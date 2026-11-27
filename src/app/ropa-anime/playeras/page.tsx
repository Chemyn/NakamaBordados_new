import ClothingCollectionPage from '../ClothingCollectionPage';
import { clothingCollections, collectionMetadata } from '../collections';

const collection = clothingCollections.playeras;
export const metadata = collectionMetadata(collection);

export default function AnimeShirtsPage() {
  return <ClothingCollectionPage collection={collection} />;
}
