import * as ImagePicker from 'expo-image-picker';

/** A photo/video chosen for an MMS reply. Only what the server accepts (images and short videos, 20 MB). */
export type PickedMedia = { uri: string; name: string; type: string };
export type PickResult = { media: PickedMedia } | { cancelled: true } | { error: string };

const MAX_BYTES = 20_000_000;

function toMedia(asset: ImagePicker.ImagePickerAsset): PickResult {
  if (asset.fileSize && asset.fileSize > MAX_BYTES) return { error: 'That file is larger than 20 MB. Choose a smaller photo or video.' };
  const ext = (asset.fileName?.split('.').pop() ?? asset.uri.split('.').pop() ?? 'jpg').toLowerCase().replace(/[^a-z0-9]/g, '') || 'jpg';
  const type = asset.mimeType ?? (asset.type === 'video' ? `video/${ext === 'mov' ? 'quicktime' : ext}` : `image/${ext === 'jpg' ? 'jpeg' : ext}`);
  return { media: { uri: asset.uri, name: asset.fileName ?? `attachment.${ext}`, type } };
}

/** Photo library (no permission prompt needed on Android's system picker). */
export async function pickFromLibrary(): Promise<PickResult> {
  try {
    const r = await ImagePicker.launchImageLibraryAsync({ mediaTypes: ['images', 'videos'], quality: 0.8, allowsMultipleSelection: false });
    return r.canceled || !r.assets?.[0] ? { cancelled: true } : toMedia(r.assets[0]);
  } catch {
    return { error: 'Could not open your photos.' };
  }
}

export async function takePhoto(): Promise<PickResult> {
  try {
    const perm = await ImagePicker.requestCameraPermissionsAsync();
    if (!perm.granted) return { error: 'Camera access is off. Allow it in Settings to take a photo.' };
    const r = await ImagePicker.launchCameraAsync({ mediaTypes: ['images'], quality: 0.8 });
    return r.canceled || !r.assets?.[0] ? { cancelled: true } : toMedia(r.assets[0]);
  } catch {
    return { error: 'Could not open the camera.' };
  }
}
