declare module "bun:test" {
  interface Matcher {
    toBe(expected: unknown): void;
    toEqual(expected: unknown): void;
    toBeNull(): void;
    toBeUndefined(): void;
    toBeGreaterThan(expected: number): void;
    toThrow(expected?: string | RegExp): void;
    readonly not: Matcher;
    readonly rejects: Matcher;
  }

  export function describe(name: string, fn: () => void): void;
  export function test(name: string, fn: () => void | Promise<void>): void;
  export function expect(value: unknown): Matcher;
}
