import { inputCls } from './Field';

export function digitGuidePlaceholderSuffix(value: string, digitCount: number): string {
  const enteredDigits = value.replace(/\D/g, '').length;
  return '0'.repeat(Math.max(0, digitCount - enteredDigits));
}

interface Props {
  value: string;
  onChange: (value: string) => void;
  digitCount: number;
  type: 'tel' | 'text';
  inputMode: 'tel' | 'numeric';
  disabled?: boolean;
  maxLength?: number;
  autoFocus?: boolean;
}

export function DigitGuideInput({
  value,
  onChange,
  digitCount,
  type,
  inputMode,
  disabled = false,
  maxLength,
  autoFocus = false,
}: Props) {
  return (
    <span className="relative block">
      <span
        aria-hidden="true"
        className="pointer-events-none absolute inset-[1px] z-0 flex items-center overflow-hidden whitespace-pre px-3 text-sm"
      >
        <span className="text-slate-900">{value}</span>
        <span className="text-slate-400">{digitGuidePlaceholderSuffix(value, digitCount)}</span>
      </span>
      <input
        className={`${inputCls} relative z-10 !bg-transparent text-transparent caret-slate-900 placeholder:text-transparent selection:bg-sky-200 selection:text-slate-900`}
        type={type}
        inputMode={inputMode}
        placeholder={'0'.repeat(digitCount)}
        value={value}
        disabled={disabled}
        maxLength={maxLength}
        autoFocus={autoFocus}
        onChange={(event) => onChange(event.target.value)}
      />
    </span>
  );
}
