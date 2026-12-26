/** Web is only used to preview screens during development. Nothing is persisted: no token ever touches browser storage. */
const memory = new Map<string, string>();

export const storage = {
  get: async (key: string) => memory.get(key) ?? null,
  set: async (key: string, value: string) => { memory.set(key, value); },
  remove: async (key: string) => { memory.delete(key); },
};
