import { inputCls } from './Field';

const PHONE_DIGIT_GUIDE_LENGTH = 12;

export function phoneDigitPlaceholderSuffix(value: string): string {
  const enteredDigits = value.replace(/\D/g, '').length;
  return '0'.repeat(Math.max(0, PHONE_DIGIT_GUIDE_LENGTH - enteredDigits));
}

interface Props {
  value: string;
  onChange: (value: string) => void;
}

export function PhoneInput({ value, onChange }: Props) {
  return (
    <span className="relative block">
      <span
        aria-hidden="true"
        className="pointer-events-none absolute inset-[1px] z-0 flex items-center overflow-hidden whitespace-pre px-3 text-sm"
      >
        <span className="text-slate-900">{value}</span>
        <span className="text-slate-400">{phoneDigitPlaceholderSuffix(value)}</span>
      </span>
      <input
        className={`${inputCls} relative z-10 !bg-transparent text-transparent caret-slate-900 placeholder:text-transparent selection:bg-sky-200 selection:text-slate-900`}
        type="tel"
        inputMode="tel"
        placeholder="000000000000"
        value={value}
        onChange={(event) => onChange(event.target.value)}
      />
    </span>
  );
}
