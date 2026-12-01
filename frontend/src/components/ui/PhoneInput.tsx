import { DigitGuideInput, digitGuidePlaceholderSuffix } from './DigitGuideInput';

const PHONE_DIGIT_GUIDE_LENGTH = 12;

export function phoneDigitPlaceholderSuffix(value: string): string {
  return digitGuidePlaceholderSuffix(value, PHONE_DIGIT_GUIDE_LENGTH);
}

interface Props {
  value: string;
  onChange: (value: string) => void;
  disabled?: boolean;
}

export function PhoneInput({ value, onChange, disabled = false }: Props) {
  return (
    <DigitGuideInput
      value={value}
      onChange={onChange}
      digitCount={PHONE_DIGIT_GUIDE_LENGTH}
      type="tel"
      inputMode="tel"
      disabled={disabled}
    />
  );
}
