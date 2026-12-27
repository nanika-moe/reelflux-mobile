export class UnauthorizedError extends Error {
  constructor(message: string) {
    super(message);
    this.name = "UnauthorizedError";
  }
}

export class ApiError extends Error {
  readonly status: number;

  constructor(message: string, status: number) {
    super(message);
    this.name = "ApiError";
    this.status = status;
  }
}

/** Text for the viewer. The message of an ApiError holds the path and the status. */
export function errorText(err: unknown): string {
  if (err instanceof ApiError && err.status === 429) {
    return "Too many requests. Wait a minute and try again.";
  }
  if (err instanceof ApiError && err.status > 0) {
    return "The server could not answer. Try again in a moment.";
  }
  return "Check your connection and try again.";
}
