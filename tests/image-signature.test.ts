import { describe, expect, it } from "vitest";
import { detectImageType } from "../lib/image-signature";

const bytes = (...values: number[]) => new Uint8Array([...values, ...new Array(16).fill(0)]);
const text = (value: string) => new TextEncoder().encode(value);

describe("detectImageType", () => {
  it("recognises the four allowed formats by their bytes", () => {
    expect(detectImageType(bytes(0xff, 0xd8, 0xff, 0xe0))).toBe("image/jpeg");
    expect(detectImageType(bytes(0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a))).toBe("image/png");
    expect(detectImageType(text("GIF89a......"))).toBe("image/gif");
    expect(detectImageType(text("RIFF\u0000\u0000\u0000\u0000WEBPVP8 "))).toBe("image/webp");
  });

  it("rejects SVG, HTML and other files whatever they are named", () => {
    expect(detectImageType(text("<svg xmlns='http://www.w3.org/2000/svg'><script>alert(1)</script></svg>"))).toBeNull();
    expect(detectImageType(text("<!DOCTYPE html><html>"))).toBeNull();
    expect(detectImageType(text("%PDF-1.7"))).toBeNull();
    expect(detectImageType(text("RIFF\u0000\u0000\u0000\u0000AVI LIST"))).toBeNull();
    expect(detectImageType(new Uint8Array())).toBeNull();
  });
});
