import StoryDetailClient from "../../../components/StoryDetailClient";

export default async function StoryPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  return <StoryDetailClient id={id} />;
}
