import { DigitGuideInput, digitGuidePlaceholderSuffix } from './DigitGuideInput';

const KTP_DIGIT_GUIDE_LENGTH = 16;

export function ktpDigitPlaceholderSuffix(value: string): string {
  return digitGuidePlaceholderSuffix(value, KTP_DIGIT_GUIDE_LENGTH);
}

interface Props {
  value: string;
  onChange: (value: string) => void;
  disabled?: boolean;
  autoFocus?: boolean;
}

export function KtpInput({ value, onChange, disabled = false, autoFocus = false }: Props) {
  return (
    <DigitGuideInput
      value={value}
      onChange={onChange}
      digitCount={KTP_DIGIT_GUIDE_LENGTH}
      type="text"
      inputMode="numeric"
      disabled={disabled}
      maxLength={KTP_DIGIT_GUIDE_LENGTH}
      autoFocus={autoFocus}
    />
  );
}
