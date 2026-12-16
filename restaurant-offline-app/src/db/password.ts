import * as Crypto from 'expo-crypto';

/** A salted digest. The device never stores the password itself. */
export async function hashPassword(password: string, salt = Crypto.randomUUID()) {
  const hash = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, `${salt}\n${password}`);
  return { salt, hash };
}

export async function verifyPassword(password: string, salt: string, hash: string) {
  const next = await hashPassword(password, salt);
  return next.hash === hash;
}
